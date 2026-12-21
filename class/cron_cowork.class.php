<?php

dol_include_once('/cowork/service/InvoiceService.php');
dol_include_once('/cowork/service/PaymentService.php');
dol_include_once('/cowork/service/ApiCoworkService.php');
dol_include_once('/cowork/class/MailFile.class.php');
dol_include_once('/multicompany/class/actions_multicompany.class.php', 'ActionsMulticompany');

require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';

class CronCowork {

    public array $errors = [];
    public string $error = '';
    private array $coworkEntities = [];
    private array $entities = [];
    
    /**
    *  Constructor
    *
    *  @param	DoliDb		$db      Database handler
    */
    public function __construct($db)
    {
           $this->db = $db;
    }

    public function createEntities(): int {
        global $conf, $user;

        $this->errors[] = 'cron update entities disabled';
        return -1;

        
        if (!class_exists('DaoMulticompany')) {
            $this->errors[] = 'Require DaoMulticompany';
            return -1;
        }

        $apiCoworkService = new \Dolibarr\Cowork\ApiCoworkService();
        $apiCoworkService->fetchUser();
        if (empty($apiCoworkService->user)) {
            $this->errors[] = 'login failed on ' . $conf->global->COWORK_API_USER;
            return -9;
        }

        $data = $apiCoworkService->getCoworks();

        if (empty($data)) {
            $this->errors[] = 'No coworks found :-/';
            return 0;
        }

        $this->output = '';

        $this->initEntities();
        foreach ($data as $place) {
            if (!isset($this->coworkEntities[$place->id])) {
                $dao = new DaoMulticompany($this->db);
                $dao->label = $place->name;
                $dao->visible = 1;
                $dao->active = 1;

                $this->coworkEntities[$place->id] = $dao->create($user);

                $this->output .= 'Create entity ' . $dao->label . ' ' . $dao->id . "\n";

                dolibarr_set_const($this->db, 'COWORK_ID', $place->id, 'chaine', 0, '', $dao->id);
            }

            if (!empty($place->invoice_companyName)) { // update
                $dao = new DaoMulticompany($this->db);
                $dao->fetch($this->coworkEntities[$place->id]);
                $dao->name = $place->invoice_companyName;
                $dao->address = $place->invoice_address;
                $dao->zip = $place->invoice_zip;
                $dao->town = $place->invoice_city;
                $dao->update($dao->id, $user);
                dolibarr_set_const($this->db, 'MAIN_INFO_SOCIETE_TEL', $place->invoice_phone, 'chaine', 0, '', $dao->id);
                dolibarr_set_const($this->db, 'MAIN_INFO_SOCIETE_MAIL', $place->invoice_email, 'chaine', 0, '', $dao->id);
                dolibarr_set_const($this->db, 'MAIN_INFO_TVAINTRA', $place->invoice_vatCode, 'chaine', 0, '', $dao->id);
                dolibarr_set_const($this->db, 'MAIN_INFO_SIRET', $place->invoice_siret, 'invoice_siret', 0, '', $dao->id);
                dolibarr_set_const($this->db, 'MAIN_INFO_SIREN', substr($place->invoice_siret, 0, 9), 'invoice_siret', 0, '', $dao->id);
                $this->output .= 'Update entity ' . $dao->label . ' ' . $dao->id . "\n";
            }
        }


        return 0;
    }

    public function createDraftContractBills(): int {
         global $user, $conf;

        $apiCoworkService = new \Dolibarr\Cowork\ApiCoworkService();

        $apiCoworkService->fetchUser();
        if (empty($apiCoworkService->user)) {
            $this->errors[] = 'login failed on ' . $conf->global->COWORK_API_USER;
            return -9;
        }

        $data = $apiCoworkService->getContractPaymentsToPay();

        if (empty($data)) {
            $this->errors[] = 'No wallet found';
            return 0;
        }

        $this->output = '';

        $invoicesToSet = [];
        
        foreach ($data as $wallet) {
            try {
                $basket = $wallet->basket;
                $contract = $wallet->contract;
                $userData = $wallet->user;
                $placeData = $wallet->place;
                $entity = $this->getEntityToSwitch($placeData->id);
                if (null === $entity) {
                    $this->output .= ' (' . $placeData->id . ' no managed) ';
                    continue; // not a managed entity
                }

                $invoice = null;

                $invoice_path = null;

                $this->output .= 'contract ' . $contract->id . PHP_EOL;
                $invoice = $this->generateContractInvoice($wallet, $entity, true);


                if (null !== $invoice) {
                    $invoice_path = DOL_DATA_ROOT . '/' . $invoice->last_main_doc;
                }
                
                $invoicesToSet[] = [$wallet->id, null === $invoice ? 'NO_INVOICE' : $invoice->ref, $invoice->last_main_doc ?? '', $invoice_path];
            } catch (Exception $exception) {
                var_dump('createSpotBills::Exception', $wallet->id, $wallet->place->id, $exception);
                $this->errors[] = 'Exception ' . $wallet->id . ' ' . $wallet->place->id . ' ' . $exception->getMessage();
                $this->output .= 'Exception ' . $wallet->id;
                
                return 0;
            }
        }

        foreach($invoicesToSet as $data) {
            $apiCoworkService->setDraftInvoiceRef($data[0], $data[1], $data[2], $data[3]);
        }
        
        return 0;
        
    }
    
    public function createSpotBills(): int {
        global $user, $conf;

        $apiCoworkService = new \Dolibarr\Cowork\ApiCoworkService();

        $apiCoworkService->fetchUser();
        if (empty($apiCoworkService->user)) {
            $this->errors[] = 'login failed on ' . $conf->global->COWORK_API_USER;
            return -9;
        }

        $data = $apiCoworkService->getPaymentsPayed();

        if (empty($data)) {
            $this->errors[] = 'No wallet found';
            return 0;
        }

        $this->output = '';

        $invoicesToSet = [];
        
        foreach ($data as $wallet) {
            try {
                $basket = $wallet->basket;
                $contract = $wallet->contract;
                $userData = $wallet->user;
                $placeData = $wallet->place;
                $entity = $this->getEntityToSwitch($placeData->id);
                
                if (null === $entity) {
                    $this->output .= ' (' . $placeData->id . ' no managed) ';
                    continue; // not a managed entity
                }

                $invoice = null;

                $invoice_path = null;
                
                if (!empty($basket)) {

                    $this->output .= 'basket ' . $basket->id . PHP_EOL;
                    $invoice = $this->generateReservationInvoice($wallet, $entity);
                    
                } else if (!empty($contract)) {
                    $this->output .= 'contract ' . $contract->id . PHP_EOL;
                    $invoice = $this->generateContractInvoice($wallet, $entity);
                }

                if (null !== $invoice) {
                    $invoice_path = DOL_DATA_ROOT . '/' . $invoice->last_main_doc;
                }
                
                $invoicesToSet[] = [$wallet->id, null === $invoice ? 'NO_INVOICE' : $invoice->ref, $invoice->last_main_doc ?? '', $invoice_path];
            } catch (Exception $exception) {
                var_dump('createSpotBills::Exception', $wallet->id, $wallet->place->id, $exception);
                $this->errors[] = 'Exception ' . $wallet->id . ' ' . $wallet->place->id . ' ' . $exception->getMessage();
                $this->output .= 'Exception ' . $wallet->id;
                
                return 0;
            }
        }

        foreach($invoicesToSet as $data) {
          $apiCoworkService->setInvoiceRef($data[0], $data[1], $data[2], $data[3]);
        }
        
        return 0;
    }

    public function createCreditNotes(): int {
        global $user, $conf;

        $apiCoworkService = new \Dolibarr\Cowork\ApiCoworkService();

        $apiCoworkService->fetchUser();
        if (empty($apiCoworkService->user)) {
            $this->errors[] = 'login failed on ' . $conf->global->COWORK_API_USER;
            return -9;
        }

        $data = $apiCoworkService->getPaymentsRefund();

        if (empty($data)) {
            $this->errors[] = 'No wallet found';
            return 0;
        }

        $this->output = '';

        $invoicesToSet = [];
        
        foreach ($data as $wallet) {
            try {
                $basket = $wallet->basket;
                $contract = $wallet->contract;
                $userData = $wallet->user;
                $placeData = $wallet->place;
                $entity = $this->getEntityToSwitch($placeData->id);
                if (null === $entity) {
                    $this->output .= ' (' . $placeData->id . ' no managed) ';
                    continue; // not a managed entity
                }

                $invoice = null;

                $invoice_path = null;
                
                $this->output .= 'credit note ' . $wallet->refundId . PHP_EOL;
                $invoice = $this->generateCreditNote($wallet, $entity);


                if (null !== $invoice) {
                    $invoice_path = DOL_DATA_ROOT . '/' . $invoice->last_main_doc;
                }
                
                $invoicesToSet[] = [$wallet->id, null === $invoice ? 'NO_INVOICE' : $invoice->ref, $invoice->last_main_doc ?? '', $invoice_path];
            } catch (Exception $exception) {
                var_dump('createCreditNotes::Exception', $wallet->id, $wallet->place->id, $exception);
                $this->errors[] = 'Exception ' . $wallet->id . ' ' . $wallet->place->id . ' ' . $exception->getMessage();
                $this->output .= 'Exception ' . $wallet->id;
                
                return 0;
            }
        }

        foreach($invoicesToSet as $data) {
            $apiCoworkService->setCreditNoteRef($data[0], $data[1], $data[2], $data[3]);
        }
        
        return 0;
    }
    
    private function initEntities(): void {
       
        if (!class_exists('DaoMulticompany')) {
            return;
        }

        $sql = "SELECT value, entity FROM " . MAIN_DB_PREFIX . "const WHERE name='COWORK_ID'";
        $result = $this->db->query($sql);

        if ($result) {
            while ($obj = $this->db->fetch_object($result)) {
                $this->coworkEntities[$obj->value] = $obj->entity;
            }
        }

        $dao = new DaoMulticompany($this->db);
        $dao->getEntities();
        $this->entities = $dao->entities;
    }

    private function getEntityToSwitch(string $coworkId) {

        if (!class_exists('DaoMulticompany')) {
            $r = new stdClass();
            $r->id = 1;
            return $r;
        }

        if (empty($this->coworkEntities)) {
            $this->initEntities();
        }

        $result = null;

        foreach ($this->entities as $entity) {
            if (isset($this->coworkEntities[$coworkId]) && $entity->active && $entity->id == $this->coworkEntities[$coworkId]) {
                $result = $entity;
                break;
            }
        }

        return $result;
    }
    
    private function generateCreditNote($wallet, $entity): ?Facture {
        global $user, $langs, $conf, $mysoc;

        $userData = $wallet->user;

        $data = [
            'ref_ext' => $wallet->refundId,
            'entity' => $entity->id,
            'thirdparty' => array_merge((array) $userData, [
                'ref_ext' => $userData->email,
                'name' => trim($userData->company) ? $userData->company : $userData->firstname . ' ' . $userData->lastname,
                ]
            ),                          
            'refund_id' => substr($wallet->refundId, 0, 30),
            'refund_amount' => substr($wallet->refundAmount, 0, 30),
            'invoice_ref' => $wallet->invoiceRef,
        ];

        $invoiceService = \Dolibarr\Cowork\InvoiceService::make($this->db, $user);
        $paymentService = \Dolibarr\Cowork\PaymentService::make($this->db, $user);

        $conf->entity = $entity->id;
        $conf->setValues($this->db);
        $mysoc->setMysoc($conf);

        $invoice = $invoiceService->createCreditNote($data);
        $this->output .= ' credit note -> ' . $invoice->ref;

        if ($invoice->getRemainToPay() < 0) {
            $paymentService->createFromInvoice($invoice, $data['refund_id']);
        } else {
            $invoice->setPaid($user);
        }

        if ($invoice->generateDocument('sponge', $langs) < 0) {
            throw new \Exception('Invoice PDF::' . $invoice->error);
        }

        $conf->entity = 1;
        $conf->setValues($this->db);
        $mysoc->setMysoc($conf);
        
        return $invoice;
        
    }

    private function generateReservationInvoice($wallet, $entity): ?Facture {

        $basket = $wallet->basket;
        $userData = $wallet->user;

        $lines = [];

        $total = 0;
        foreach ($basket->reservations as $reservation) {
            $dateStart = new \DateTime($reservation->dateStart, new \DateTimeZone("UTC"));
            $dateEnd = new \DateTime($reservation->dateEnd, new \DateTimeZone("UTC"));

            $description = 'Salle ' . $reservation->roomName . ($reservation->deskReference ? ', bureau ' . $reservation->deskReference : '')
                    . ' le ' . $dateStart->format('d/m/Y') . ' de ' . $dateStart->format('H:i') . ' à ' . $dateEnd->format('H:i');
            $lines[] = array_merge((array) $reservation, [
                'description' => $description,
                'dateStart' => $dateStart->getTimestamp(),
                'dateEnd' => $dateEnd->getTimestamp(),
                'subprice' => $reservation->price,
                'tvatx' => $basket->vatRate,
                'price' => $reservation->price * (1 + ($basket->vatRate / 100)),
            ]);

            $total += $reservation->price;

        }
        
        foreach ($basket->tickets as $ticket) {
            $dateStart = new \DateTime('now', new \DateTimeZone("UTC"));
            $dateEnd = new \DateTime($ticket->date_end, new \DateTimeZone("UTC"));
            
            $description = $ticket->label;
            $lines[] = array_merge((array) $ticket, [
                'description' => $description,
                'dateStart' => $dateStart->getTimestamp(),
                'dateEnd' => $dateEnd->getTimestamp(),
                'subprice' => $ticket->amount,
                'tvatx' => $basket->vatRate,
                'price' => $ticket->amount * (1 + ($basket->vatRate / 100)),
            ]);

            $total += $ticket->amount;

        }

        // Event seats, one per participant (absent from the API before the events)
        foreach ($basket->eventTickets ?? [] as $eventTicket) {
            $dateStart = new \DateTime($eventTicket->dateStart, new \DateTimeZone("UTC"));
            $dateEnd = new \DateTime($eventTicket->dateEnd, new \DateTimeZone("UTC"));

            $lines[] = array_merge((array) $eventTicket, [
                'description' => $eventTicket->title . ' le ' . $dateStart->format('d/m/Y') . ' de ' . $dateStart->format('H:i') . ' à ' . $dateEnd->format('H:i')
                    . ' - ' . $eventTicket->rateLabel . ' - ' . $eventTicket->name,
                'dateStart' => $dateStart->getTimestamp(),
                'dateEnd' => $dateEnd->getTimestamp(),
                'subprice' => $eventTicket->amount,
                'tvatx' => $basket->vatRate,
                'price' => $eventTicket->amount * (1 + ($basket->vatRate / 100)),
            ]);

            $total += $eventTicket->amount;
        }

        // Promo code: a negative line with the discount excluding VAT computed by the API,
        // so the invoice total matches the amount paid by the member
        $discount = (float) ($basket->discount ?? 0);
        if ($discount > 0) {
            $promoCode = $basket->promoCode ?? null;
            $description = 'Remise';
            if (!empty($promoCode)) {
                $value = $promoCode->type === 'percent'
                    ? '-'.str_replace('.', ',', (string) (float) $promoCode->value).' %'
                    : '-'.number_format((float) $promoCode->value, 2, ',', ' ').' € HT';
                $description = 'Code promo '.$promoCode->code.' ('.$value.')';
            }
            $lines[] = [
                'description' => $description,
                'subprice' => -$discount,
                'tvatx' => $basket->vatRate,
                'price' => -$discount * (1 + ($basket->vatRate / 100)),
            ];

            // Rounded: a 100 % code leaves exactly 0, no invoice, like a basket paid in points
            $total = round($total - $discount, 2);
        }


        return $this->getInvoice($total, $entity->id, $wallet, $userData, $lines);
    }

    private function generateInvoice(int $entity, $data, bool $draft = false) {
        global $user, $langs, $conf, $mysoc;

        $invoiceService = \Dolibarr\Cowork\InvoiceService::make($this->db, $user);
        $paymentService = \Dolibarr\Cowork\PaymentService::make($this->db, $user);

        $filigramm = $conf->global->FACTURE_DRAFT_WATERMARK;
        $conf->entity = $entity;
        $conf->setValues($this->db);
        $mysoc->setMysoc($conf);
        $conf->global->FACTURE_DRAFT_WATERMARK = $filigramm;

        $invoice = $invoiceService->create($data, !$draft);
        $this->output .= ' invoice '.($draft ? 'draft' : 'final').' -> ' . $invoice->ref;
        if (!$draft && !empty($data['payment_id'])) {
            if ($invoice->getRemainToPay() > 0) {
                $paymentService->createFromInvoice($invoice, $data['payment_id'], empty($data['payment_type']) ? 'CB' : $data['payment_type']);
            } else {
                $invoice->setPaid($user);
            }
        }

        if ($invoice->generateDocument('sponge', $langs) < 0) {
            throw new \Exception('Invoice PDF::' . $invoice->error);
        }

        $conf->entity = 1;
        $conf->setValues($this->db);
        $mysoc->setMysoc($conf);

        return $invoice;
    }

    private function generateContractInvoice($wallet, $entity, bool $draft = false): ?Facture {
        global $langs;

        $contract = $wallet->contract;
        $userData = $wallet->user;

        $lines = [];
        $descriptions = [];

        $daysTrans = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

        $dateStart = new \DateTime($wallet->dateStart, new \DateTimeZone("UTC"));
        $dateEnd = new \DateTime($wallet->dateEnd, new \DateTimeZone("UTC"));

        foreach ($contract->days as $day => $deskId) {
            $desk = null;
            if (empty($desk) || $desk->id !== $deskId) {
                foreach ($contract->desks as $desk) {
                    if ($desk->id === $deskId) {
                        break;
                    }
                }
            }
            $dayString = $langs->trans($daysTrans[(int) $day]);
            $descriptions[] = 'Salle ' . $desk->room_name . ($desk->reference ? ', bureau ' . $desk->reference : '')
                    . ' le ' . $dayString;
        }

        foreach ($contract->points as $k => $nb) {
            if ($nb > 0) {
                $descriptions[] = $nb . ' point(s) ' . $langs->trans('coworkType' . $k);
            }
        }

        $ammount_ttc = $wallet->amount;
        $vat_rate = $wallet->place->vat_rate; //TODO contract vat_rate
        $amount_ht = $ammount_ttc / ( 1 + ($vat_rate / 100) ) / (1 - ($contract->discount_percent / 100));
         
        if(!empty($contract->products)) {
            foreach($contract->products as $cp) {
                $descriptions[] = $cp->product->name." x ".$cp->quantity;
                /*$lines[] = array_merge((array) $cp, [
                    'description' => $cp->product->name,
                    'subprice' => $cp->product->price,
                    'tvatx' => $vat_rate,
                    'quantity' => $cp->quantity,
                    'price' => $cp->product->price * $cp->quantity * ( 1 + ($vat_rate / 100) ),
                    'remise_percent' => 0,
                    'dateStart' => $dateStart->getTimestamp(),
                    'dateEnd' => $dateEnd->getTimestamp(),
                ]);*/
            }
        }
                
//var_dump($ammount_ttc, $amount_ht, $vat_rate, $contract->discount_percent);exit;
        $lines[] = array_merge((array) $contract, [
            'description' => implode("<br />", $descriptions),
            'subprice' => $amount_ht,
            'tvatx' => $vat_rate,
            'price' => $ammount_ttc,
            'remise_percent' => $contract->discount_percent,
            'dateStart' => $dateStart->getTimestamp(),
            'dateEnd' => $dateEnd->getTimestamp(),
        ]);
    // var_dump($lines);exit;   
        return $this->getInvoice($wallet->amount, $entity->id, $wallet, $userData, $lines,$draft);
    }

    /**
     * @param float $amount
     * @param int $entity
     * @param stdclass $wallet
     * @param stdclass $userData
     * @param array $lines
     * @return Facture|null
     * @throws Exception
     */
    private function getInvoice(float $amount, int $entity, \stdclass $wallet, \stdclass $userData, array $lines, bool $draft = false): ?Facture {
        if ($amount === 0.0) {
            return null;
        }

        $invoice = $this->generateInvoice($entity, [
            'ref_ext' => $wallet->id,
            'entity' => $entity,
            'thirdparty' => array_merge((array) $userData, [
                'ref_ext' => $userData->email,
                'name' => trim($userData->company) ? $userData->company : $userData->firstname . ' ' . $userData->lastname,
                    ]
            ),
            'lines' => $lines,
            'payment_id' => substr($wallet->paymentId, 0, 30) ?? 'prepaid_contract',
            'payment_type' => $wallet->paymentType ?? 'CB',
            'refund_id' => substr($wallet->paymentId, 0, 30) ?? 'prepaid_contract',
        ], $draft);

        return $invoice;
    }
}
