<?php

namespace APISubiektGT\SubiektGT;

use COM;
use APISubiektGT\Logger;
use APISubiektGT\MSSql;
use APISubiektGT\SubiektGT\SubiektObj;
use Exception;


class Customer extends SubiektObj
{
    protected $customerGt = false;
    protected $email;
    protected $ref_id = false;
    protected $firstname;
    protected $lastname;
    protected $post_code;
    protected $city;
    protected $tax_id = '';
    protected $company_name = '';
    protected $address;
    protected $address_no = '';
    protected $phone = false;
    protected $is_company = false;


    public function __construct($subiektGt, $customerDetail = [])
    {
        parent::__construct($subiektGt, $customerDetail);
        Logger::getInstance()->log('debug', 'Tworzenie obiektu klienta: ' . json_encode($customerDetail), __CLASS__ . '->' . __FUNCTION__, __LINE__);
        $this->excludeAttr('customerGt');

        // Wniosek o typie kontrahenta na podstawie danych wejściowych.
        // Zewnętrzne integracje często nie wysyłają is_company, a mimo to podają NIP i nazwę firmy.
        if (!$this->is_company) {
            $looksLikeCompany =
                (!empty($this->company_name)) ||
                (!empty($this->tax_id) && strlen(preg_replace('/[^0-9A-Za-z]/', '', (string)$this->tax_id)) >= 10);
            if ($looksLikeCompany) {
                $this->is_company = true;
            }
        }

        // Polski NIP zostaje 10 cyframi (prefiks PL jest zdejmowany).
        // Zagraniczny VAT (CZ, DE, …) szukamy najpierw w całości, z prefiksem kraju —
        // tak jest zapisany kontrahent w Subiekcie. Sam numer bez prefiksu potrafi
        // trafić w osobę utworzoną wcześniej (np. „Główny Kontakt”).
        list($clean_tax_id, $country, $tax_number) = $this->splitTaxId($this->tax_id);
        $is_foreign_vat = ($country !== '' && $country !== 'PL' && $tax_number !== '');
        if ($is_foreign_vat) {
            $this->is_company = true;
            $this->tax_id = $clean_tax_id;
        }

        $lookup_keys = array();
        if ($is_foreign_vat) {
            $lookup_keys[] = $clean_tax_id;
            $lookup_keys[] = $country . ' ' . $tax_number;
        } elseif ($tax_number !== '') {
            $lookup_keys[] = $tax_number;
            if ($clean_tax_id !== '' && $clean_tax_id !== $tax_number) {
                $lookup_keys[] = $clean_tax_id;
                $lookup_keys[] = $country . ' ' . $tax_number;
            }
        }

        if ($this->is_company && !empty($lookup_keys)) {
            Logger::getInstance()->log(
                'api',
                'Szukam kontrahenta po NIP: ' . implode(' | ', $lookup_keys)
                    . ($is_foreign_vat ? ' (zagraniczny VAT, prefiks ' . $country . ')' : ' (NIP bez prefiksu kraju)'),
                __CLASS__ . '->' . __FUNCTION__,
                __LINE__
            );
            $this->loadCustomerByKeys($subiektGt, $lookup_keys);
        }

        // ref_id = symbol. Dla zagranicznego VAT nie wolno wpaść w symbol równy
        // samemu numerowi (bez prefiksu) — to zwykle zła osoba, nie firma.
        $ref_id = trim((string)$this->ref_id);
        $ref_norm = strtoupper(preg_replace('/[\s\-]/', '', $ref_id));
        $ref_is_bare_foreign_number = $is_foreign_vat && $ref_norm === $tax_number;
        if (!$this->customerGt && $ref_id !== '' && !$ref_is_bare_foreign_number && $subiektGt->Kontrahenci->Istnieje($ref_id)) {
            $this->customerGt = $subiektGt->Kontrahenci->Wczytaj($ref_id);
            $this->getGtObject();
            $this->is_exists = true;
        }

        // Jeśli kontrahent istnieje i został wczytany, getGtObject() nadpisuje pola z payloadu
        // danymi z Subiekta. Przy aktualizacji chcemy zachować wartości z requestu (tam gdzie podano).
        if ($this->customerGt && !empty($customerDetail) && is_array($customerDetail)) {
            $overrides = [
                'email',
                'ref_id',
                'firstname',
                'lastname',
                'post_code',
                'city',
                'tax_id',
                'company_name',
                'address',
                'address_no',
                'phone',
                'is_company',
            ];
            foreach ($overrides as $k) {
                if (array_key_exists($k, $customerDetail)) {
                    $this->{$k} = $customerDetail[$k];
                }
            }
        }

        // Jesli nie ma to tworzy
        if (!$this->customerGt) {
            $this->customerGt = $subiektGt->Kontrahenci->Dodaj();
            $this->setGtObject();
            
            
            if (!$this->customerGt->Zapisz()) {
                throw new Exception('Nie udało się zapisać klienta w Subiekcie GT');
            }
            
            
            $saved_nip = $this->customerGt->NIP;
            if (empty($saved_nip)) {
                throw new Exception('Nie udało się zapisać NIPu klienta');
            }
            
            $this->customerGt = $subiektGt->Kontrahenci->Wczytaj($saved_nip);
            if (!$this->customerGt) {
                throw new Exception('Nie udało się wczytać zapisanego klienta');
            }
            
            $this->getGtObject();
            $this->is_exists = true;

            Logger::getInstance()->log('debug', 'Dodano nowego klienta do Subiekta: ' . json_encode([
                'NIP' => $saved_nip,
                'Symbol' => $this->customerGt->Symbol
            ]), __CLASS__ . '->' . __FUNCTION__, __LINE__);
        }
    }

    /**
     * @return array{0:string,1:string,2:string} clean, country, number
     */
    protected function splitTaxId($taxId)
    {
        $clean = strtoupper(preg_replace('/[\s\-]/', '', (string)$taxId));
        if (preg_match('/^([A-Z]{2})([A-Z0-9]+)$/', $clean, $m)) {
            return array($clean, $m[1], $m[2]);
        }
        return array($clean, '', $clean);
    }

    protected function loadCustomerByKeys($subiektGt, array $keys)
    {
        foreach ($keys as $key) {
            $key = trim((string)$key);
            if ($key === '') {
                continue;
            }
            try {
                if ($subiektGt->Kontrahenci->Istnieje($key)) {
                    $loaded = $subiektGt->Kontrahenci->Wczytaj($key);
                    if ($loaded) {
                        $this->customerGt = $loaded;
                        $this->getGtObject();
                        $this->is_exists = true;
                        Logger::getInstance()->log(
                            'api',
                            'Kontrahent znaleziony po symbolu: ' . $key . ', NIP=' . $this->tax_id,
                            __CLASS__ . '->' . __FUNCTION__,
                            __LINE__
                        );
                        return true;
                    }
                }
            } catch (\Throwable $e) {
                Logger::getInstance()->log(
                    'api',
                    'Istnieje/Wczytaj(' . $key . ') nieudane: ' . $e->getMessage(),
                    __CLASS__ . '->' . __FUNCTION__,
                    __LINE__
                );
            }
        }

        $symbol = $this->findSymbolByTaxKeys($keys);
        if ($symbol === null || $symbol === '') {
            return false;
        }
        try {
            if (!$subiektGt->Kontrahenci->Istnieje($symbol)) {
                return false;
            }
            $loaded = $subiektGt->Kontrahenci->Wczytaj($symbol);
            if (!$loaded) {
                return false;
            }
            $this->customerGt = $loaded;
            $this->getGtObject();
            $this->is_exists = true;
            Logger::getInstance()->log(
                'api',
                'Kontrahent znaleziony po NIP w SQL, symbol=' . $symbol . ', NIP=' . $this->tax_id,
                __CLASS__ . '->' . __FUNCTION__,
                __LINE__
            );
            return true;
        } catch (\Throwable $e) {
            Logger::getInstance()->log(
                'api',
                'Wczytaj po SQL (' . $symbol . ') nieudane: ' . $e->getMessage(),
                __CLASS__ . '->' . __FUNCTION__,
                __LINE__
            );
            return false;
        }
    }

    protected function findSymbolByTaxKeys(array $keys)
    {
        $in = array();
        foreach ($keys as $key) {
            $key = strtoupper(preg_replace('/[\s\-]/', '', (string)$key));
            if ($key === '' || !preg_match('/^[A-Z0-9]+$/', $key)) {
                continue;
            }
            $in[$key] = "'" . $key . "'";
        }
        if (!$in) {
            return null;
        }
        $list = implode(',', $in);
        $sql = "SELECT TOP 1 kh_Symbol
            FROM vwKlienci
            WHERE REPLACE(REPLACE(UPPER(LTRIM(RTRIM(ISNULL(adr_NIP, '')))), ' ', ''), '-', '') IN ($list)
               OR REPLACE(REPLACE(UPPER(LTRIM(RTRIM(ISNULL(kh_Symbol, '')))), ' ', ''), '-', '') IN ($list)
            ORDER BY CASE WHEN ISNULL(kh_Typ, 0) = 2 THEN 1 ELSE 0 END, kh_Id";
        try {
            $rows = MSSql::getInstance()->query($sql);
        } catch (\Throwable $e) {
            Logger::getInstance()->log(
                'api',
                'Szukanie kontrahenta po NIP w SQL nieudane: ' . $e->getMessage(),
                __CLASS__ . '->' . __FUNCTION__,
                __LINE__
            );
            return null;
        }
        if (empty($rows[0]['kh_Symbol'])) {
            return null;
        }
        return trim((string)$rows[0]['kh_Symbol']);
    }

    protected function setGtObject()
    {
        list($clean_tax_id, $country, $tax_number) = $this->splitTaxId($this->tax_id);
        $is_foreign_vat = ($country !== '' && $country !== 'PL' && $tax_number !== '');
        if ($is_foreign_vat) {
            $this->tax_id = $clean_tax_id;
            $this->is_company = true;
        }

        if ($this->is_company && (strlen((string)$this->tax_id) >= 10 || $is_foreign_vat)) {
            if (strlen($this->company_name) == 0) {
                throw new Exception('Nie można utworzyć klienta brak jego nazwy!');
            }
            $this->customerGt->NazwaPelna = $this->company_name;
            $this->customerGt->Nazwa = mb_substr($this->company_name, 0, 40);
            $this->customerGt->Osoba = 0;
            $this->customerGt->NIP = $this->tax_id;

        } else {
            $this->customerGt->Osoba = 1;
            $this->customerGt->OsobaImie = substr($this->firstname, 0, 20);
            $this->customerGt->OsobaNazwisko = substr($this->lastname, 0, 50);
            $this->customerGt->NazwaPelna = $this->firstname . ' ' . $this->lastname;
            $this->customerGt->NIP = $this->tax_id;
        }

        // Symbol w Subiekcie bywa wymagany i nie może być pusty.
        // Preferujemy NIP (jeśli jest), potem ref_id, a na końcu zostawiamy istniejący Symbol.
        $candidateSymbol = null;
        if (!empty($this->tax_id)) {
            $candidateSymbol = (string)$this->tax_id;
        } elseif (!empty($this->ref_id)) {
            $candidateSymbol = (string)$this->ref_id;
        }
        if ($candidateSymbol !== null) {
            $this->customerGt->Symbol = mb_substr($candidateSymbol, 0, 20);
        }

        $this->customerGt->Email = $this->email;
        $this->customerGt->Miejscowosc = $this->city;
        $this->customerGt->KodPocztowy = substr($this->post_code, 0, 6);
        $this->customerGt->Ulica = substr($this->address, 0, 60);
        $this->customerGt->NrDomu = substr($this->address_no, 0, 10);
        

        if ($this->phone) {
            if ($this->customerGt->Telefony->Liczba == 0) {
                $phoneGt = $this->customerGt->Telefony->Dodaj($this->phone);
            } else {
                $phoneGt = $this->customerGt->Telefony->Element(1);

            }
            $phoneGt->Nazwa = 'Primary';
            $phoneGt->Numer = $this->phone;
            $phoneGt->Typ = 3;
        }
        return true;
    }

    protected function getGtObject()
    {
        $this->is_company = !$this->customerGt->Osoba;
        $this->gt_id = $this->customerGt->Identyfikator;
        $this->ref_id = $this->customerGt->Symbol;
        $this->company_name = $this->customerGt->NazwaPelna;
        $this->tax_id = $this->customerGt->NIP;
        $this->firstname = $this->customerGt->OsobaImie;
        $this->lastname = $this->customerGt->OsobaNazwisko;
        $this->email = $this->customerGt->Email;
        $this->city = $this->customerGt->Miejscowosc;
        $this->post_code = $this->customerGt->KodPocztowy;
        $this->address = $this->customerGt->Ulica;
        $this->address_no = $this->customerGt->NrDomu;

        if ($this->customerGt->Telefony->Liczba > 0) {
            $phoneGt = $this->customerGt->Telefony->Element(1);
            $this->phone = $phoneGt->Numer;
        }
        return true;
    }

    static public function getCustomerById($id)
    {
        $sql = "SELECT * FROM vwKlienci WHERE kh_Id = {$id}";
        $data = MSSql::getInstance()->query($sql);
        if (!isset($data[0])) {
            return false;
        }
        $data = $data[0];
        Logger::getInstance()->log('debug', 'Pobrano dane klienta z Subiektu: ' . json_encode($data), __CLASS__ . '->' . __FUNCTION__, __LINE__);
        $ret_data = array(
            'ref_id' => $data['kh_Symbol'],
            'company_name' => $data['Firma'],
            'tax_id' => $data['adr_NIP'],
            'fullname' => $data['adr_NazwaPelna'],
            'email' => $data['kh_EMail'],
            'city' => $data['adr_Miejscowosc'],
            'post_code' => $data['adr_Kod'],
            'address' => $data['adr_Adres'],
            'phone' => $data['adr_Telefon'],
            'is_company' => $data['kh_Typ'] == 2 ? false : true,
        );
        return $ret_data;
    }

    public static function getAllCustomers($subiektGtCom, $limit = 1000, $offset = 0)
    {
        $customers = array();
        $customersGt = $subiektGtCom->Kontrahenci;

        // Ustawienie filtru, aby pobrać wszystkich kontrahentów
//        $customersGt->Filtry->Zeruj();

        $count = $customersGt->Liczba();
        $end = min($offset + $limit, $count);

        for ($i = $offset + 1; $i <= $end; $i++) {
            $customerGt = $customersGt->Element($i);

            $customer = array(
                'gt_id' => $customerGt->Identyfikator,
                'ref_id' => $customerGt->Symbol,
                'is_company' => !$customerGt->Osoba,
                'company_name' => $customerGt->NazwaPelna,
                'tax_id' => $customerGt->NIP,
                'firstname' => $customerGt->OsobaImie,
                'lastname' => $customerGt->OsobaNazwisko,
                'email' => $customerGt->Email,
                'city' => $customerGt->Miejscowosc,
                'post_code' => $customerGt->KodPocztowy,
                'address' => $customerGt->Ulica,
                'address_no' => $customerGt->NrDomu,
                'caretaker' => $customerGt->CrmOsobaKontaktowa
            );

            if ($customerGt->Telefony->Liczba > 0) {
                $phoneGt = $customerGt->Telefony->Element(1);
                $customer['phone'] = $phoneGt->Numer;
            }

            $customers[] = $customer;
        }

        return array(
            'customers' => $customers,
            'total_count' => $count,
            'limit' => $limit,
            'offset' => $offset
        );
    }

    public function add()
    {
        $this->customerGt = $this->subiektGt->Kontrahenci->Dodaj();
        $this->setGtObject();
        $this->customerGt->Zapisz();
        Logger::getInstance()->log('api', 'Utworzono klienta od klienta: ' . $this->customerGt->Symbol, __CLASS__ . '->' . __FUNCTION__, __LINE__);
        $this->gt_id = $this->customerGt->Identyfikator;
        return array('gt_id' => $this->customerGt->Identyfikator);
    }

    public function update()
    {
        if (!$this->customerGt) {
            return false;
        }
        $this->setGtObject();
        $this->customerGt->Zapisz();
        Logger::getInstance()->log('api', 'Zaktualizowano klienta od klienta: ' . $this->customerGt->Symbol, __CLASS__ . '->' . __FUNCTION__, __LINE__);
        return true;
    }

    public function updateCustomer()
    {
        return $this->update();
    }

    public function getGt()
    {
        return $this->customerGt;
    }

    public function get()
    {
        if (!$this->customerGt) {
            return false;
        }
        
        return array(
            'gt_id' => $this->gt_id,
            'ref_id' => $this->ref_id,
            'company_name' => $this->company_name,
            'tax_id' => $this->tax_id,
            'firstname' => $this->firstname,
            'lastname' => $this->lastname,
            'email' => $this->email,
            'city' => $this->city,
            'post_code' => $this->post_code,
            'address' => $this->address,
            'address_no' => $this->address_no,
            'phone' => $this->phone,
            'is_company' => $this->is_company
        );
    }

    public function getCustomerOrders($tax_id = null)
    {
        try {
            Logger::getInstance()->log('api', 'Rozpoczęcie getCustomerOrders z NIP: ' . ($tax_id ?? $this->tax_id), __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            // Jeśli nie podano NIPu, używamy NIPu z aktualnego obiektu
            $search_tax_id = $tax_id ?? $this->tax_id;
            
            if (empty($search_tax_id)) {
                Logger::getInstance()->log('api', 'Brak NIPu do wyszukania klienta', __CLASS__ . '->' . __FUNCTION__, __LINE__);
                return [];
            }

            Logger::getInstance()->log('api', 'Próba wyszukania klienta po NIP: ' . $search_tax_id, __CLASS__ . '->' . __FUNCTION__, __LINE__);

            // Najpierw szukamy klienta po NIPie
            $sql = "SELECT kh_Id as gt_id, kh_NrIdent as customer_ident 
                    FROM vwKlienci 
                    WHERE adr_NIP = '{$search_tax_id}'";
            
            Logger::getInstance()->log('api', 'Wykonuję zapytanie SQL: ' . $sql, __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            $customer_data = MSSql::getInstance()->query($sql);
            
            Logger::getInstance()->log('api', 'Wynik zapytania SQL: ' . json_encode($customer_data), __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            if (empty($customer_data)) {
                Logger::getInstance()->log('api', 'Nie znaleziono klienta o NIP: ' . $search_tax_id, __CLASS__ . '->' . __FUNCTION__, __LINE__);
                return [];
            }

            $customer_gt_id = (int) $customer_data[0]['gt_id'];
            Logger::getInstance()->log('api', 'Znaleziono klienta gt_id: ' . $customer_gt_id, __CLASS__ . '->' . __FUNCTION__, __LINE__);

            // Pobieramy dokumenty ZK (16) po ID płatnika – unikamy dok_NrIdentNabywcy (pusty lookup i „Kolekcja Zamowienia nie jest dostępna”)
            $sql = "SELECT 
                        dok_NrPelny as order_ref,
                        dok_DataWyst as issue_date,
                        dok_WartNetto as net_value,
                        dok_WartVat as vat_value,
                        dok_WartBrutto as gross_value,
                        dok_WartMag as projected_value,
                        (dok_WartTwNetto - dok_WartMag) as projected_profit,
                        dok_Status as status
                    FROM dok__Dokument 
                    WHERE dok_PlatnikId = {$customer_gt_id}
                    AND dok_Typ = 16
                    ORDER BY dok_DataWyst DESC";
            
            Logger::getInstance()->log('api', 'Wykonuję zapytanie SQL po dokumenty: ' . $sql, __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            $data = MSSql::getInstance()->query($sql);
            $orders = [];
            
            foreach ($data as $row) {
                $orders[] = [
                    'order_ref' => $row['order_ref'],
                    'issue_date' => $row['issue_date'],
                    'net_value' => $row['net_value'],
                    'vat_value' => $row['vat_value'],
                    'gross_value' => $row['gross_value'],
                    'projected_value' => $row['projected_value'],
                    'projected_profit' => $row['projected_profit'],
                    'status' => $row['status']
                ];
            }
            
            Logger::getInstance()->log('api', 'Znaleziono dokumentów: ' . count($orders), __CLASS__ . '->' . __FUNCTION__, __LINE__);
            Logger::getInstance()->log('api', 'Lista dokumentów: ' . json_encode($orders), __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            return $orders;
        } catch (Exception $e) {
            Logger::getInstance()->log('api', 'Błąd podczas pobierania dokumentów: ' . $e->getMessage() . "\n" . $e->getTraceAsString(), __CLASS__ . '->' . __FUNCTION__, __LINE__);
            return [];
        }
    }

    public static function getCustomerZKDocuments($subiektGtCom, $tax_id)
    {
        try {
            Logger::getInstance()->log('api', 'Rozpoczęcie getCustomerZKDocuments dla NIP: ' . $tax_id, __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            if (empty($tax_id)) {
                Logger::getInstance()->log('api', 'Brak NIPu do wyszukania klienta', __CLASS__ . '->' . __FUNCTION__, __LINE__);
                return [];
            }

            // Najpierw szukamy klienta po NIPie
            $sql = "SELECT kh_Id as gt_id, kh_Symbol as customer_ident, adr_NIP as nip 
                    FROM vwKlienci 
                    WHERE adr_NIP = '{$tax_id}'";
            
            Logger::getInstance()->log('api', 'Wykonuję zapytanie SQL po klienta: ' . $sql, __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            $customer_data = MSSql::getInstance()->query($sql);
            
            Logger::getInstance()->log('api', 'Wynik zapytania po klienta: ' . json_encode($customer_data), __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            if (empty($customer_data)) {
                Logger::getInstance()->log('api', 'Nie znaleziono klienta o NIP: ' . $tax_id, __CLASS__ . '->' . __FUNCTION__, __LINE__);
                return [];
            }

            $customer_gt_id = (int) $customer_data[0]['gt_id'];
            Logger::getInstance()->log('api', 'Znaleziono klienta gt_id: ' . $customer_gt_id, __CLASS__ . '->' . __FUNCTION__, __LINE__);

            // Pobieramy dokumenty ZK (16) po ID płatnika – unikamy dok_NrIdentNabywcy (pusty lookup i „Kolekcja Zamowienia nie jest dostępna”)
            $sql = "SELECT 
                        dok_NrPelny as order_ref,
                        dok_DataWyst as issue_date,
                        dok_WartNetto as net_value,
                        dok_WartVat as vat_value,
                        dok_WartBrutto as gross_value,
                        dok_WartMag as projected_value,
                        (dok_WartTwNetto - dok_WartMag) as projected_profit,
                        dok_Status as status,
                        dok_Typ as doc_type,
                        dok_NrIdentNabywcy as buyer_ident
                    FROM dok__Dokument 
                    WHERE dok_PlatnikId = {$customer_gt_id}
                    AND dok_Typ = 16
                    ORDER BY dok_DataWyst DESC";
            
            Logger::getInstance()->log('api', 'Wykonuję zapytanie SQL po dokumenty: ' . $sql, __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            $data = MSSql::getInstance()->query($sql);
            
            Logger::getInstance()->log('api', 'Wynik zapytania po dokumenty: ' . json_encode($data), __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            $documents = [];
            
            foreach ($data as $row) {
                $documents[] = [
                    'order_ref' => $row['order_ref'],
                    'issue_date' => $row['issue_date'],
                    'net_value' => $row['net_value'],
                    'vat_value' => $row['vat_value'],
                    'gross_value' => $row['gross_value'],
                    'projected_value' => $row['projected_value'],
                    'projected_profit' => $row['projected_profit'],
                    'status' => $row['status'],
                    'doc_type' => $row['doc_type'],
                    'buyer_ident' => $row['buyer_ident']
                ];
            }
            
            Logger::getInstance()->log('api', 'Liczba znalezionych dokumentów: ' . count($documents), __CLASS__ . '->' . __FUNCTION__, __LINE__);
            
            return $documents;
        } catch (Exception $e) {
            Logger::getInstance()->log('api', 'Błąd podczas pobierania dokumentów: ' . $e->getMessage() . "\n" . $e->getTraceAsString(), __CLASS__ . '->' . __FUNCTION__, __LINE__);
            return [];
        }
    }

}

?>