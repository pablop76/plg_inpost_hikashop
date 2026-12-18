<?php
/**
 * Testy wtyczki InPost na zainstalowanej Joomli z HikaShopem.
 *
 * Uruchomienie:
 *   php tests/run.php
 *
 * Co jest prawdziwe: baza sklepu, zapis zamówienia przez HikaShopa, zdarzenia
 * wtyczek, treść wiadomości o zamówieniu. Co jest podstawione: wywołania API
 * InPost (żadne żądanie nie wychodzi do ShipX) i przekierowania.
 *
 * Żadna wiadomość nie jest wysyłana: zamówienie powstaje z wyłączoną wysyłką,
 * a treść potwierdzenia jest tylko budowana i czytana.
 *
 * Dane testowe (klient, adres, zamówienia bez pozycji) są fikcyjne i kasowane
 * na końcu, także przy błędzie.
 */

require_once __DIR__ . '/bootstrap-joomla.php';

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Database\DatabaseInterface;
use Pablop76\Plugin\HikashopShipping\InpostHika\Extension\InpostHika;

$zdane     = 0;
$bledy     = 0;
$pominiete = 0;

// Wolny port na atrapę ShipX (sekcja 14). Adres musi być znany przed deklaracją WtyczkaTestowa.
$gniazdo = stream_socket_server('tcp://127.0.0.1:0');
define('INPOST_ATRAPA_URL', 'http://' . stream_socket_get_name($gniazdo, false));
fclose($gniazdo);

/**
 * Komunikaty Joomli z kolejki (kolejka zostaje opróżniona).
 *
 * @return array{tekst: string, typy: list<string>}
 */
function kolejka(): array
{
    $k = Factory::getApplication()->getMessageQueue(true);

    return [
        'tekst' => implode(' | ', array_map(static fn ($m) => (string) $m['message'], $k)),
        'typy'  => array_values(array_unique(array_map(static fn ($m) => (string) $m['type'], $k))),
    ];
}

function wynik(string $opis, bool $ok, string $szczegol = ''): void
{
    global $zdane, $bledy;

    if ($ok) {
        $zdane++;
        echo '  OK   ' . $opis . PHP_EOL;

        return;
    }

    $bledy++;
    echo '  BLAD ' . $opis . ($szczegol !== '' ? ': ' . $szczegol : '') . PHP_EOL;
}

function naglowek(string $tytul): void
{
    echo PHP_EOL . $tytul . PHP_EOL;
}

/**
 * Wtyczka z podstawionym API InPost. Nic nie wychodzi do sieci.
 */
final class WtyczkaTestowa extends InpostHika
{
    // Adresy ShipX podmienione na atrapę na tym komputerze: nawet prawdziwe callShipXApi nie dojdzie do InPost.
    const SHIPX_API_URL = INPOST_ATRAPA_URL . '/prod';
    const SHIPX_API_URL_SANDBOX = INPOST_ATRAPA_URL . '/sandbox';

    /** true = prawdziwe callShipXApi (curl) do atrapy ShipX zamiast podstawionych odpowiedzi */
    public bool $siec = false;

    /** @var list<array{metoda: string, adres: string}> */
    public array $wywolaniaApi = [];

    /** @var list<mixed> kolejne odpowiedzi na POST (tworzenie przesyłki) */
    public array $odpowiedziPost = [];

    public ?object $odpowiedzGet = null;

    public ?object $odpowiedzDelete = null;

    /** odpowiedź na pobranie etykiety (null = błąd połączenia; przy błędzie HTTP treść odpowiedzi, jak w callShipXApi) */
    public ?string $odpowiedzSurowa = null;

    /** @var list<mixed> treść kolejnych żądań POST */
    public array $danePost = [];

    /** @var list<int> */
    public array $przekierowania = [];

    public bool $zaplecze = true;

    public ?object $parametryDostawy = null;

    public string $plikDziennika = '';

    protected function callShipXApi($method, $endpoint, $data = null, $shippingParams = null, $rawResponse = false)
    {
        $this->wywolaniaApi[] = ['metoda' => (string) $method, 'adres' => (string) $endpoint];

        if ($this->siec) {
            return parent::callShipXApi($method, $endpoint, $data, $shippingParams, $rawResponse);
        }

        if ($method === 'POST') {
            $this->danePost[] = $data;

            return array_shift($this->odpowiedziPost);
        }

        if ($rawResponse) {
            return $this->odpowiedzSurowa;
        }

        if ($method === 'GET') {
            return $this->odpowiedzGet;
        }

        if ($method === 'DELETE') {
            return $this->odpowiedzDelete;
        }

        return null;
    }

    protected function redirectToOrder($orderId)
    {
        $this->przekierowania[] = (int) $orderId;
    }

    protected function isAdminContext()
    {
        return $this->zaplecze;
    }

    protected function getShippingParamsForOrder($order)
    {
        return $this->parametryDostawy ?? parent::getShippingParamsForOrder($order);
    }

    protected function resolveDebugLogPath()
    {
        return $this->plikDziennika !== '' ? $this->plikDziennika : parent::resolveDebugLogPath();
    }

    protected function fetchTrackingNumberWithRetry($shipmentId, $shippingParams, $maxAttempts = 4, $delayMs = 1200)
    {
        return null;
    }

    public function pole(): void
    {
        $this->ensureOrderFieldExists();
    }

    public function ileWywolan(string $metoda): int
    {
        return count(array_filter($this->wywolaniaApi, static fn (array $w): bool => $w['metoda'] === $metoda));
    }

    public function zarezerwuj($orderId)
    {
        return $this->claimShipmentSlot($orderId);
    }

    public function zwolnij($orderId, $claim = null)
    {
        return $this->releaseShipmentClaim($orderId, $claim);
    }

    public function utworz($order, $kod, $parametry, $rozmiar = 'small')
    {
        $this->handleCreateShipment($order, $kod, $parametry, $rozmiar);
    }

    public function api($metoda, $adres, $dane, $parametry, $surowa = false)
    {
        return $this->callShipXApi($metoda, $adres, $dane, $parametry, $surowa);
    }

    public function parametryMetody($order)
    {
        return $this->getShippingParamsForOrder($order);
    }

    public function utworzKuriera($order, $parametry, array $paczka)
    {
        $this->handleCreateShipment($order, '', $parametry, '', $paczka);
    }

    public function adresOdbiorcy($adres, $usluga)
    {
        return $this->buildReceiverAddress($adres, $usluga);
    }

    public function odtworz($order, $parametry)
    {
        $this->handleRecreateShipment($order, $parametry);
    }

    public function etykieta($order, $parametry)
    {
        $this->handleGetLabel($order, $parametry);
    }

    public function odmowa($wynik)
    {
        return $this->isDefiniteRefusal($wynik);
    }

    public function zapiszDebug($komunikat, $dane, $parametry)
    {
        $this->debug($komunikat, $dane, $parametry);
    }
}

function nowaWtyczka(): WtyczkaTestowa
{
    $dispatcher = Factory::getContainer()->get('dispatcher');

    return new WtyczkaTestowa($dispatcher, ['name' => 'inpost_hika', 'type' => 'hikashopshipping']);
}

// Tryb pomocniczy w osobnym procesie, dla ścieżek kończących się exit/die (odmowa przy złym
// tokenie formularza, wysłanie PDF etykiety). Wywołuje go sekcja 12 i 13, bez przygotowania danych.
//   php tests/run.php --proces akcja <akcja> <id zamówienia> <0|1 token>
//   php tests/run.php --proces etykieta <id zamówienia>
//   php tests/run.php --proces pole   (ensureOrderFieldExists działa raz na proces)
if (($argv[1] ?? '') === '--proces') {
    $w = nowaWtyczka();

    if (($argv[2] ?? '') === 'pole') {
        $w->pole();
        echo 'POLE';
        exit(0);
    }
    $w->parametryDostawy = (object) ['enable_shipx' => 1, 'require_confirmed' => 0, 'shipx_token' => 't', 'shipx_organization_id' => '1', 'api_mode' => 'sandbox'];

    if (($argv[2] ?? '') === 'etykieta') {
        $w->odpowiedzSurowa = "%PDF-1.4\natrapa etykiety\n%%EOF";
        $w->etykieta((object) ['order_id' => (int) ($argv[3] ?? 0)], $w->parametryDostawy);
        echo 'BEZ-PDF';
        exit(1);
    }

    $w->odpowiedziPost  = [(object) ['error' => 'validation_failed', '_httpCode' => 400]];
    $w->odpowiedzDelete = (object) ['status' => 'cancelled', '_httpCode' => 200];
    register_shutdown_function(static function () use ($w): void {
        echo PHP_EOL . 'API:' . count($w->wywolaniaApi);
    });

    $we = Factory::getApplication()->getInput();
    $we->set('inpost_action', (string) ($argv[3] ?? ''));
    $we->set('order_id', (int) ($argv[4] ?? 0));
    $we->set('locker_name', 'KRA010M');
    if (($argv[5] ?? '0') === '1') {
        $we->post->set(Joomla\CMS\Session\Session::getFormToken(), '1');
    }

    ob_start();
    $w->onAfterOrderProductsListingDisplay(hikashop_get('class.order')->get((int) ($argv[4] ?? 0)), 'order_back_show');
    ob_end_clean();
    echo 'AKCJA-WYKONANA';
    exit(0);
}

// --- przygotowanie ---------------------------------------------------

$pdo    = polaczenieZBaza();
$prefix = przedrostekTabel();
$app    = Factory::getApplication();

// Wtyczka zmienia dawną nazwę pola zamówienia w języku procesu (CLI), więc po testach wraca nazwa sprzed nich.
$nazwaPolaNaStarcie = $pdo->query("SELECT field_realname FROM {$prefix}hikashop_field WHERE field_namekey = 'inpost_locker'")->fetchColumn();
register_shutdown_function(static function () use ($pdo, $prefix, $nazwaPolaNaStarcie): void {
    if ($nazwaPolaNaStarcie !== false) {
        $pdo->prepare("UPDATE {$prefix}hikashop_field SET field_realname = :n WHERE field_namekey = 'inpost_locker'")->execute([':n' => $nazwaPolaNaStarcie]);
    }
});

$idMetody = (int) $pdo->query(
    "SELECT shipping_id FROM {$prefix}hikashop_shipping WHERE shipping_type = 'inpost_hika'
     ORDER BY shipping_published DESC, shipping_id ASC LIMIT 1"
)->fetchColumn();

if ($idMetody <= 0) {
    fwrite(STDERR, 'Brak metody dostawy inpost_hika w HikaShopie.' . PHP_EOL);
    exit(2);
}

$znacznik   = bin2hex(random_bytes(4));
$paczkomat  = 'TST' . strtoupper(substr($znacznik, 0, 3)) . 'M - Testowa 1, Testowo';
$kod        = strtok($paczkomat, ' ');
$waluta     = (int) hikashop_config()->get('main_currency', 1);

$pdo->prepare("
    INSERT INTO {$prefix}hikashop_user (user_cms_id, user_email, user_partner_email, user_params)
    VALUES (0, :email, '', '')
")->execute([':email' => 'test-inpost-' . $znacznik . '@example.invalid']);
$idKlienta = (int) $pdo->lastInsertId();

$pdo->prepare("
    INSERT INTO {$prefix}hikashop_address
        (address_user_id, address_type, address_firstname, address_lastname, address_street,
         address_post_code, address_city, address_telephone, address_published)
    VALUES (:klient, 'shipping', 'Jan', 'Testowy', 'Testowa 1', '00-001', 'Testowo', '600100200', 1)
")->execute([':klient' => $idKlienta]);
$idAdresu = (int) $pdo->lastInsertId();

// Zamówienie do testów ShipX: wstawione wprost, bez pozycji (bez wpływu na magazyn).
$pdo->prepare("
    INSERT INTO {$prefix}hikashop_order
        (order_number, order_user_id, order_created, order_modified, order_status, order_type,
         order_full_price, order_currency_id, order_shipping_id, order_shipping_method,
         order_shipping_address_id, order_billing_address_id, order_token, inpost_locker)
    VALUES
        (:numer, :klient, :teraz, :teraz, 'confirmed', 'sale',
         12.34, :waluta, :metoda, 'inpost_hika', :adres, :adres, :token, :paczkomat)
")->execute([
    ':numer'     => 'INPTEST' . strtoupper($znacznik),
    ':klient'    => $idKlienta,
    ':teraz'     => time(),
    ':waluta'    => $waluta,
    ':metoda'    => $idMetody,
    ':adres'     => $idAdresu,
    ':token'     => bin2hex(random_bytes(16)),
    ':paczkomat' => $paczkomat,
]);
$idShipx = (int) $pdo->lastInsertId();

$idNowego      = 0;
$dodatkowe     = [];
$katalogLogow  = sys_get_temp_dir() . '/inpost_test_' . $znacznik;
$nazwaKopii    = 'inpost_test_' . $znacznik;
$stanSesji     = $app->getUserState('hikashop.inpost_locker', '');

register_shutdown_function(static function () use ($pdo, $prefix, $idKlienta, $idAdresu, $idShipx, &$idNowego, &$dodatkowe, $katalogLogow, $nazwaKopii, $app, $stanSesji): void {
    try {
        $pdo->prepare("DELETE FROM {$prefix}hikashop_email_log WHERE email_log_name = :nazwa")->execute([':nazwa' => $nazwaKopii]);
    } catch (Throwable $blad) {
        // Witryna bez historii wiadomości HikaShopa: nie ma czego sprzątać.
    }

    foreach (array_filter(array_merge([$idShipx, $idNowego], $dodatkowe)) as $id) {
        $pdo->prepare("DELETE FROM {$prefix}hikashop_order WHERE order_id = :id")->execute([':id' => $id]);
        $pdo->prepare("DELETE FROM {$prefix}hikashop_history WHERE history_order_id = :id")->execute([':id' => $id]);
        $pdo->prepare("DELETE FROM {$prefix}hikashop_order_product WHERE order_id = :id")->execute([':id' => $id]);
    }

    $pdo->prepare("DELETE FROM {$prefix}hikashop_address WHERE address_id = :id")->execute([':id' => $idAdresu]);
    $pdo->prepare("DELETE FROM {$prefix}hikashop_user WHERE user_id = :id")->execute([':id' => $idKlienta]);

    foreach ((array) glob($katalogLogow . '/*') as $plik) {
        @unlink($plik);
    }
    @rmdir($katalogLogow);

    $app->setUserState('hikashop.inpost_locker', $stanSesji);
});

$numerPrzesylki = static function (int $orderId) use ($pdo, $prefix) {
    $q = $pdo->prepare("SELECT inpost_shipment_id FROM {$prefix}hikashop_order WHERE order_id = :id");
    $q->execute([':id' => $orderId]);

    return $q->fetchColumn();
};

$ustawNumer = static function (int $orderId, ?string $wartosc) use ($pdo, $prefix): void {
    $pdo->prepare("UPDATE {$prefix}hikashop_order SET inpost_shipment_id = :w WHERE order_id = :id")
        ->execute([':w' => $wartosc, ':id' => $orderId]);
};

echo 'Joomla: ' . JPATH_BASE . ', metoda dostawy: ' . $idMetody . ', paczkomat testowy: ' . $kod . PHP_EOL;

// --- 1. Paczkomat w zamówieniu od chwili jego utworzenia -------------------

naglowek('1. Paczkomat zapisany razem z zamówieniem (pierwsze wiadomości)');

// Zdarzenia obsługuje wtyczka zainstalowana w witrynie, tak jak przy prawdziwym zakupie.
PluginHelper::importPlugin('hikashopshipping');

$orderClass = hikashop_get('class.order');
$orderClass->sendEmailAfterOrderCreation = false;

$budujZamowienie = static function () use ($idKlienta, $waluta, $idMetody, $idAdresu): stdClass {
    $zamowienie                            = new stdClass();
    $zamowienie->order_user_id             = $idKlienta;
    $zamowienie->order_status              = 'created';
    $zamowienie->order_type                = 'sale';
    $zamowienie->order_currency_id         = $waluta;
    $zamowienie->order_full_price          = 12.34;
    $zamowienie->order_shipping_id         = $idMetody;
    $zamowienie->order_shipping_method     = 'inpost_hika';
    $zamowienie->order_shipping_address_id = $idAdresu;
    $zamowienie->order_billing_address_id  = $idAdresu;
    $zamowienie->order_shipping_params         = new stdClass();
    $zamowienie->order_shipping_params->prices = [];

    return $zamowienie;
};

// Bez wybranego paczkomatu zamówienie nie może powstać.
$app->setUserState('hikashop.inpost_locker', '');
$bezPaczkomatu = $budujZamowienie();
$zapisane      = $orderClass->save($bezPaczkomatu);
wynik('bez wybranego paczkomatu zamówienie nie powstaje', empty($zapisane), 'zapisano ' . var_export($zapisane, true));

if (!empty($zapisane)) {
    $idNowego = (int) $zapisane;
}

$app->getMessageQueue(true);

$app->setUserState('hikashop.inpost_locker', $paczkomat);
$nowe     = $budujZamowienie();
$idNowego = (int) $orderClass->save($nowe);
wynik('z wybranym paczkomatem zamówienie powstaje', $idNowego > 0);

$q = $pdo->prepare("SELECT inpost_locker, order_shipping_params FROM {$prefix}hikashop_order WHERE order_id = :id");
$q->execute([':id' => $idNowego]);
$wiersz = $q->fetch(PDO::FETCH_ASSOC) ?: ['inpost_locker' => null, 'order_shipping_params' => ''];

wynik(
    'paczkomat jest w kolumnie zamówienia zaraz po zapisie',
    $wiersz['inpost_locker'] === $paczkomat,
    'w bazie: ' . var_export($wiersz['inpost_locker'], true)
);
wynik('paczkomat jest w parametrach dostawy zaraz po zapisie', str_contains((string) $wiersz['order_shipping_params'], $kod));
wynik('ceny dostawy w parametrach zostały', str_contains((string) $wiersz['order_shipping_params'], 'prices'));

// Treść potwierdzenia budujemy tak, jak robi to HikaShop w trakcie zapisu zamówienia,
// ale niczego nie wysyłamy.
$trescMaila = '';

try {
    $doMaila = $orderClass->get($idNowego);
    $orderClass->loadOrderNotification($doMaila, 'order_creation_notification');
    $trescMaila = (string) ($doMaila->mail->body ?? '');
} catch (Throwable $blad) {
    $trescMaila = '';
    echo '  (budowanie wiadomości: ' . $blad->getMessage() . ')' . PHP_EOL;
}

wynik('treść potwierdzenia zamówienia została zbudowana', strlen($trescMaila) > 500, 'długość ' . strlen($trescMaila));
wynik('potwierdzenie zamówienia dla klienta zawiera paczkomat', str_contains($trescMaila, $kod));

$trescDlaSklepu = '';

try {
    $doMaila = $orderClass->get($idNowego);
    $orderClass->loadOrderNotification($doMaila, 'order_admin_notification');
    $trescDlaSklepu = (string) ($doMaila->mail->body ?? '');
} catch (Throwable $blad) {
    echo '  (budowanie wiadomości dla sklepu: ' . $blad->getMessage() . ')' . PHP_EOL;
}

wynik('powiadomienie o nowym zamówieniu dla sklepu zawiera paczkomat', str_contains($trescDlaSklepu, $kod));

// Punkt wysłany z formularzem kasy wygrywa z sesją. Do 4.2.24 liczyła się tylko sesja, a zapis
// AJAX wyboru mógł nie dojść albo nie zdążyć przed „Zamawiam”: zamówienie dostawało stary punkt.
// Koszyk w postaci, w jakiej HikaShop 6.8 go zapisuje (JSON) i wczytuje (json_decode).
$paczkomatB = 'TSTB' . strtoupper(substr($znacznik, 3, 3)) . 'M - Próbna 2, Kraków';
$kodB       = strtok($paczkomatB, ' ');
$zapiszZamowienie = static function (stdClass $zamowienie) use ($orderClass, &$dodatkowe, $pdo, $prefix): array {
    $id = (int) $orderClass->save($zamowienie);

    if ($id > 0) {
        $dodatkowe[] = $id;
    }

    $q = $pdo->prepare("SELECT inpost_locker, order_shipping_params FROM {$prefix}hikashop_order WHERE order_id = :id");
    $q->execute([':id' => $id]);

    return [$id, $q->fetch(PDO::FETCH_ASSOC) ?: ['inpost_locker' => null, 'order_shipping_params' => '']];
};

$app->setUserState('hikashop.inpost_locker', $paczkomat);
$zFormularza       = $budujZamowienie();
$zFormularza->cart = (object) ['cart_params' => json_decode(json_encode((object) ['shipping' => [0 => (object) [$idMetody => ['inpost_locker' => $paczkomatB]]]]))];
[$idB, $wierszB]   = $zapiszZamowienie($zFormularza);

wynik('punkt z formularza kasy ma pierwszeństwo przed starszym wyborem w sesji', $wierszB['inpost_locker'] === $paczkomatB, 'w bazie: ' . var_export($wierszB['inpost_locker'], true));
wynik('punkt z formularza jest też w parametrach dostawy', str_contains((string) $wierszB['order_shipping_params'], $kodB));

$trescB = '';

try {
    $doMaila = $orderClass->get($idB);
    $orderClass->loadOrderNotification($doMaila, 'order_creation_notification');
    $trescB = (string) ($doMaila->mail->body ?? '');
} catch (Throwable $blad) {
    echo '  (budowanie wiadomości: ' . $blad->getMessage() . ')' . PHP_EOL;
}

wynik('potwierdzenie zawiera punkt z formularza, a nie ze starszej sesji', str_contains($trescB, $kodB) && !str_contains($trescB, $kod));

// Dane innej metody dostawy w koszyku nie są punktem tej metody.
$app->setUserState('hikashop.inpost_locker', '');
$innaMetoda       = $budujZamowienie();
$innaMetoda->cart = (object) ['cart_params' => json_decode(json_encode((object) ['shipping' => [0 => (object) [($idMetody + 1000) => ['inpost_locker' => $paczkomatB]]]]))];
[$idInna]         = $zapiszZamowienie($innaMetoda);
wynik('punkt zapisany przy innej metodzie dostawy nie trafia do zamówienia', $idInna === 0);
$app->getMessageQueue(true);

// Wartość, która nie jest nazwą punktu InPost, nie przechodzi.
$app->setUserState('hikashop.inpost_locker', 'to nie jest paczkomat');
[$idZly] = $zapiszZamowienie($budujZamowienie());
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));
wynik('zamówienie z wartością, która nie jest punktem InPost, nie powstaje', $idZly === 0, 'zapisano ' . $idZly);
wynik('klient czyta, że punkt jest nieprawidłowy', str_contains($komunikaty, Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_INVALID_POINT')) && !str_contains($komunikaty, 'PLG_HIKASHOPSHIPPING'), $komunikaty);

// PaczkoPunkt (nazwa z myślnikiem) jest poprawnym punktem.
$app->setUserState('hikashop.inpost_locker', 'POP-TST' . strtoupper(substr($znacznik, 0, 2)) . ' - Sklep Testowy, Testowo');
[$idPop, $wierszPop] = $zapiszZamowienie($budujZamowienie());
wynik('zamówienie z PaczkoPunktem (POP-…) powstaje', $idPop > 0 && str_starts_with((string) $wierszPop['inpost_locker'], 'POP-TST'));
$app->getMessageQueue(true);

// Zapis AJAX: bez znaczników i bez nieograniczonej długości.
foreach (['<a href="https://example.invalid/x">Kliknij</a> KRA010M' => 'Kliknij KRA010M', str_repeat('A', 100000) => str_repeat('A', 255)] as $wyslane => $oczekiwane) {
    $app->getInput()->post->set('inpost_locker_save', $wyslane);
    nowaWtyczka();
    $wSesji = (string) $app->getUserState('hikashop.inpost_locker', '');
    wynik('zapis AJAX porządkuje wartość (' . strlen($wyslane) . ' znaków)', $wSesji === $oczekiwane, 'w sesji ' . strlen($wSesji) . ' znaków: ' . mb_substr($wSesji, 0, 40));
}
$app->getInput()->post->set('inpost_locker_save', '');

$app->setUserState('hikashop.inpost_locker', '');
$app->getMessageQueue(true);

// --- 2. Rezerwacja na czas tworzenia przesyłki ----------------------------

naglowek('2. Rezerwacja zamówienia na czas tworzenia przesyłki');

$wtyczka   = nowaWtyczka();
$pierwsza  = $wtyczka->zarezerwuj($idShipx);
$druga     = $wtyczka->zarezerwuj($idShipx);

wynik('pierwsza rezerwacja się udaje', is_string($pierwsza) && str_starts_with($pierwsza, 'pending:'));
wynik('druga rezerwacja tego samego zamówienia jest odrzucona', $druga === false);
wynik('w bazie stoi rezerwacja', $numerPrzesylki($idShipx) === $pierwsza);
wynik('cudzej rezerwacji nie da się zwolnić', $wtyczka->zwolnij($idShipx, 'pending:1') === false && $numerPrzesylki($idShipx) === $pierwsza);
wynik('własną rezerwację da się zwolnić', $wtyczka->zwolnij($idShipx, $pierwsza) === true && $numerPrzesylki($idShipx) === null);

$ustawNumer($idShipx, '555001');
wynik('zamówienia z numerem przesyłki nie da się zarezerwować', $wtyczka->zarezerwuj($idShipx) === false && $numerPrzesylki($idShipx) === '555001');
wynik('zwalnianie rezerwacji nie kasuje numeru przesyłki', $wtyczka->zwolnij($idShipx) === false && $numerPrzesylki($idShipx) === '555001');
$ustawNumer($idShipx, null);

wynik('odpowiedź 400 to odmowa', $wtyczka->odmowa((object) ['_httpCode' => 400, 'error' => 'validation_failed']) === true);
wynik('odpowiedź 401 to odmowa', $wtyczka->odmowa((object) ['_httpCode' => 401]) === true);
wynik('brak odpowiedzi to nie odmowa', $wtyczka->odmowa(null) === false);
wynik('odpowiedź 500 to nie odmowa', $wtyczka->odmowa((object) ['_httpCode' => 500]) === false);
wynik('odpowiedź 502 bez JSON to nie odmowa', $wtyczka->odmowa((object) ['_httpCode' => 502, '_raw' => '<html>']) === false);

// --- 3. Tworzenie przesyłki ----------------------------------------------

naglowek('3. Tworzenie przesyłki: brak odpowiedzi, odmowa, sukces, powtórne kliknięcie');

$parametry = (object) [
    'enable_shipx'          => 1,
    'api_mode'              => 'sandbox',
    'shipx_token'           => 'token-testowy',
    'shipx_organization_id' => '1',
    'debug'                 => 0,
    'default_parcel_size'   => 'small',
    'sending_method'        => 'parcel_locker',
    'require_confirmed'     => 1,
];

$zamowienie = $orderClass->get($idShipx);

// Brak odpowiedzi InPost: nie wiadomo, czy przesyłka powstała.
$w = nowaWtyczka();
$w->odpowiedziPost = [null];
$w->utworz($zamowienie, $kod, $parametry);
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));

wynik('bez odpowiedzi InPost wtyczka woła API jeden raz', $w->ileWywolan('POST') === 1);
wynik('bez odpowiedzi InPost rezerwacja zostaje', str_starts_with((string) $numerPrzesylki($idShipx), 'pending:'), 'w bazie: ' . var_export($numerPrzesylki($idShipx), true));
wynik(
    'administrator czyta, że wynik jest nieznany',
    $komunikaty === Text::sprintf('PLG_HIKASHOPSHIPPING_INPOST_HIKA_CREATE_UNKNOWN', $idShipx)
        && str_contains($komunikaty, '#' . $idShipx) && !str_contains($komunikaty, 'PLG_HIKASHOPSHIPPING'),
    $komunikaty
);

// Kolejne kliknięcie przy rezerwacji: InPost nie jest wołany.
$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['id' => 999001, '_httpCode' => 201]];
$w->utworz($zamowienie, $kod, $parametry);
$app->getMessageQueue(true);

wynik('przy rezerwacji ponowne kliknięcie nie woła InPost', $w->ileWywolan('POST') === 0);
wynik('przy rezerwacji ponowne kliknięcie nie zapisuje przesyłki', str_starts_with((string) $numerPrzesylki($idShipx), 'pending:'));

$w->zwolnij($idShipx);

// Błąd serwera InPost: też nie wiadomo.
$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['_httpCode' => 500, '_raw' => 'Internal Server Error']];
$w->utworz($zamowienie, $kod, $parametry);
$app->getMessageQueue(true);

wynik('po błędzie 500 rezerwacja zostaje', str_starts_with((string) $numerPrzesylki($idShipx), 'pending:'));

$w->zwolnij($idShipx);

// Jednoznaczna odmowa: można próbować od razu jeszcze raz.
$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['error' => 'validation_failed', 'details' => (object) ['target_point' => ['does_not_exist']], '_httpCode' => 400]];
$w->utworz($zamowienie, $kod, $parametry);
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));

wynik('po odmowie InPost rezerwacja jest zwolniona', $numerPrzesylki($idShipx) === null, 'w bazie: ' . var_export($numerPrzesylki($idShipx), true));
wynik('po odmowie administrator czyta powód', str_contains($komunikaty, 'paczkomatu nie istnieje'), $komunikaty);
wynik('po odmowie nie ma komunikatu o nieznanym wyniku', !str_contains($komunikaty, Text::sprintf('PLG_HIKASHOPSHIPPING_INPOST_HIKA_CREATE_UNKNOWN', $idShipx)));
wynik('do InPost idzie kod punktu wielkimi literami', ($w->danePost[0]['custom_attributes']['target_point'] ?? null) === strtoupper($kod), var_export($w->danePost[0]['custom_attributes']['target_point'] ?? null, true));

// PaczkoPunkt: ShipX przyjmuje nazwę dosłownie, z myślnikiem (do 4.2.24 myślnik był wycinany).
$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['error' => 'validation_failed', '_httpCode' => 400]];
$w->utworz($zamowienie, 'pop-kra12 - Sklep, Kraków', $parametry);
$app->getMessageQueue(true);

wynik('PaczkoPunkt: do InPost idzie „POP-KRA12”', ($w->danePost[0]['custom_attributes']['target_point'] ?? null) === 'POP-KRA12', var_export($w->danePost[0]['custom_attributes']['target_point'] ?? null, true));

// Sukces.
$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['id' => 777001, 'tracking_number' => 'TESTTRACK' . strtoupper($znacznik), '_httpCode' => 201]];
$w->utworz($zamowienie, $kod, $parametry);
$app->getMessageQueue(true);

wynik('po sukcesie numer przesyłki zastępuje rezerwację', (string) $numerPrzesylki($idShipx) === '777001', 'w bazie: ' . var_export($numerPrzesylki($idShipx), true));

// Kliknięcie przy istniejącej przesyłce.
$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['id' => 777002, '_httpCode' => 201]];
$w->utworz($zamowienie, $kod, $parametry);
$app->getMessageQueue(true);

wynik('przy istniejącej przesyłce InPost nie jest wołany', $w->ileWywolan('POST') === 0);
wynik('istniejąca przesyłka zostaje przy zamówieniu', (string) $numerPrzesylki($idShipx) === '777001');

// „Utwórz ponownie”: razem z numerem przesyłki znika jej numer nadania.
$pdo->prepare("UPDATE {$prefix}hikashop_order SET inpost_tracking_number = 'STARYNUMER0001' WHERE order_id = :id")->execute([':id' => $idShipx]);
$w = nowaWtyczka();
$w->odpowiedzDelete = (object) ['status' => 'cancelled', '_httpCode' => 200];
$w->odtworz($zamowienie, $parametry);
$app->getMessageQueue(true);
$q = $pdo->prepare("SELECT inpost_shipment_id, inpost_tracking_number FROM {$prefix}hikashop_order WHERE order_id = :id");
$q->execute([':id' => $idShipx]);
$poOdtworzeniu = $q->fetch(PDO::FETCH_ASSOC);

wynik('„Utwórz ponownie” anuluje przesyłkę w InPost', $w->ileWywolan('DELETE') === 1);
wynik('„Utwórz ponownie” zdejmuje numer przesyłki i numer nadania', $poOdtworzeniu['inpost_shipment_id'] === null && $poOdtworzeniu['inpost_tracking_number'] === null, json_encode($poOdtworzeniu));

// Dalsze testy panelu potrzebują przesyłki 777001.
$ustawNumer($idShipx, '777001');

// --- 4. Panel ShipX w zapleczu -------------------------------------------

naglowek('4. Panel ShipX: widok zamówienia, faktura, wiadomość');

$rysuj = static function (WtyczkaTestowa $wtyczka, object $zamowienie, string $typ): string {
    ob_start();
    $wtyczka->onAfterOrderProductsListingDisplay($zamowienie, $typ);

    return (string) ob_get_clean();
};

$zrownowazony = static fn (string $html): bool => substr_count($html, '<div') === substr_count($html, '</div>');

// Pytanie z okna potwierdzenia w tej postaci, w jakiej trafia do atrybutu onsubmit.
$pytanie = static fn (string $klucz, string ...$wartosci): string => htmlspecialchars(
    (string) json_encode(Text::sprintf($klucz, ...$wartosci)),
    ENT_QUOTES,
    'UTF-8'
);

$zamowienie = $orderClass->get($idShipx);

// Faktura w zapleczu: sama ramka z paczkomatem.
$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$w->odpowiedzGet     = (object) ['status' => 'confirmed', 'tracking_number' => 'TESTTRACK', '_httpCode' => 200];
$html = $rysuj($w, $zamowienie, 'order_back_invoice');

wynik('faktura: jest ramka z paczkomatem', str_contains($html, 'inpost_locker_info') && str_contains($html, $kod));
wynik('faktura: nie ma panelu ShipX ani przycisków', !str_contains($html, 'inpost_shipx_admin') && !str_contains($html, 'inpost_action'));
wynik('faktura: bez pytania API InPost', count($w->wywolaniaApi) === 0);

// Widok zamówienia, przesyłka potwierdzona (nie da się anulować).
$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$w->odpowiedzGet     = (object) ['status' => 'confirmed', 'tracking_number' => 'TESTTRACK', '_httpCode' => 200];
$html = $rysuj($w, $zamowienie, 'order_back_show');

wynik('widok zamówienia: jest panel ShipX', str_contains($html, 'inpost_shipx_admin') && str_contains($html, 'get_label'));
wynik('widok zamówienia: znaczniki div są zrównoważone', $zrownowazony($html), substr_count($html, '<div') . ' otwarć, ' . substr_count($html, '</div>') . ' zamknięć');
wynik('przesyłka potwierdzona: ostrzeżenie o drugiej płatnej przesyłce przed kliknięciem', str_contains($html, $pytanie('PLG_HIKASHOPSHIPPING_INPOST_HIKA_RECREATE_CONFIRM_PAID', '777001', 'confirmed')));

// Przesyłka jeszcze do anulowania.
$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$w->odpowiedzGet     = (object) ['status' => 'created', 'tracking_number' => 'TESTTRACK', '_httpCode' => 200];
$html = $rysuj($w, $zamowienie, 'order_back_show');

wynik('przesyłka niepotwierdzona: zwykłe pytanie o anulowanie', str_contains($html, $pytanie('PLG_HIKASHOPSHIPPING_INPOST_HIKA_RECREATE_CONFIRM', '777001')));
wynik('oba pytania mają różną treść', $pytanie('PLG_HIKASHOPSHIPPING_INPOST_HIKA_RECREATE_CONFIRM', '777001') !== $pytanie('PLG_HIKASHOPSHIPPING_INPOST_HIKA_RECREATE_CONFIRM_PAID', '777001', 'confirmed'));

// Błąd pobierania etykiety: komunikat dla administratora, bez ostrzeżeń PHP z kodu wtyczki.
$w = nowaWtyczka();
$w->odpowiedzSurowa = null;
$ostrzezenia = [];
set_error_handler(static function (int $nr, string $tresc, string $plik = '', int $linia = 0) use (&$ostrzezenia): bool {
    if (str_contains(str_replace('\\', '/', $plik), 'inpost_hika')) {
        $ostrzezenia[] = $tresc . ' (linia ' . $linia . ')';
    }

    return true;
});
$w->etykieta($zamowienie, $parametry);
restore_error_handler();
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));

wynik('błąd etykiety: komunikat dla administratora', str_contains($komunikaty, 'etykiety'), $komunikaty);
wynik('błąd etykiety: bez ostrzeżeń PHP', $ostrzezenia === [], implode(' / ', $ostrzezenia));

// Błąd etykiety z opisem od InPost: administrator widzi treść, znaczniki HTML są zabezpieczone.
$w = nowaWtyczka();
$w->odpowiedzSurowa = '{"status":404,"error":"resource_not_found","message":"Etykieta <b>niedostępna</b>"}';
$w->etykieta($zamowienie, $parametry);
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));

wynik('błąd etykiety: komunikat zawiera opis od InPost', str_contains($komunikaty, 'Etykieta &lt;b&gt;niedostępna&lt;/b&gt;'), $komunikaty);
wynik('błąd etykiety: HTML z odpowiedzi nie trafia do komunikatu', !str_contains($komunikaty, '<b>'), $komunikaty);

// Odpowiedzi sandboxu ShipX (17.12.2026), gdy na koncie skończyły się środki: przesyłka stoi na offer_selected.
$transakcja = static fn (string $blad): array => [(object) ['status' => 'failure', 'details' => (object) ['status' => 422, 'error' => $blad]]];
foreach ([
    'brak środków'                          => [(object) ['status' => 'offer_selected', 'transactions' => $transakcja('debt_collection')], true],
    'inny błąd płatności'                   => [(object) ['status' => 'offer_selected', 'transactions' => $transakcja('inny')], false],
    'przetwarzanie, bez transakcji'         => [(object) ['status' => 'created', 'transactions' => []], false],
    'opłacona za drugim razem'              => [(object) ['status' => 'confirmed', 'transactions' => $transakcja('debt_collection')], false],
    'brak odpowiedzi o przesyłce'           => [null, false],
] as $opis => [$stanPrzesylki, $oSrodkach]) {
    $w = nowaWtyczka();
    $w->odpowiedzSurowa = '{"status":400,"error":"invalid_action","message":"shipment_status_incorrect"}';
    $w->odpowiedzGet    = $stanPrzesylki;
    $w->etykieta($zamowienie, $parametry);
    $komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));
    wynik(
        'etykieta niegotowa, ' . $opis . ': ' . ($oSrodkach ? 'panel pisze o środkach, bez „odczekaj”' : 'zwykły komunikat „odczekaj”'),
        str_contains($komunikaty, Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_LABEL_NO_FUNDS')) === $oSrodkach && str_contains($komunikaty, 'odczekaj') !== $oSrodkach,
        $komunikaty
    );
}

// Rezerwacja.
$ustawNumer($idShipx, 'pending:' . (time() - 60));
$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$html = $rysuj($w, $zamowienie, 'order_back_show');

wynik('rezerwacja: jest przycisk odblokowania', str_contains($html, 'release_pending'));
wynik('rezerwacja: nie ma przycisku tworzenia przesyłki', !str_contains($html, 'create_shipment'));
wynik('rezerwacja: bez pytania API InPost', count($w->wywolaniaApi) === 0);
wynik('rezerwacja: znaczniki div są zrównoważone', $zrownowazony($html));

// Bez przesyłki.
$ustawNumer($idShipx, null);
$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$html = $rysuj($w, $zamowienie, 'order_back_show');

wynik('bez przesyłki: jest formularz tworzenia', str_contains($html, 'create_shipment'));
wynik('bez przesyłki: znaczniki div są zrównoważone', $zrownowazony($html));

// Wiadomość e-mail: sama ramka.
$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$html = $rysuj($w, $zamowienie, 'email_notification_html');

wynik('wiadomość: jest ramka, nie ma panelu ShipX', str_contains($html, 'inpost_locker_info') && !str_contains($html, 'inpost_shipx_admin'));

// HikaShop zapisuje kopię każdej wiadomości (wtyczka „Historia e-maili”), a jego tabele
// mają zwykle kodowanie utf8mb3, które nie mieści znaków czterobajtowych, czyli emotikon.
// Taki znak wraca z bazy jako „?”, więc piktogram paczki jest w HTML zapisany kodem.
$czterobajtowe = static fn (string $tresc): bool => preg_match('/[\x{10000}-\x{10FFFF}]/u', $tresc) === 1;
$piktogram     = html_entity_decode('&#128230;', ENT_QUOTES, 'UTF-8');

wynik('wiadomość: w ramce jest piktogram paczki zapisany kodem HTML', str_contains($html, '&#128230; '));
wynik('wiadomość: ramka bez znaków czterobajtowych', !$czterobajtowe($html));

// To samo na prawdziwej bazie i tym połączeniem, którym pisze HikaShop.
$zBazy = null;

try {
    $db      = Factory::getContainer()->get(DatabaseInterface::class);
    $tabela  = $db->quoteName('#__inpost_test_utf8mb3');
    $db->setQuery('CREATE TEMPORARY TABLE ' . $tabela . ' (tresc text NOT NULL) DEFAULT CHARACTER SET utf8')->execute();
    $db->setQuery('INSERT INTO ' . $tabela . ' (tresc) VALUES (' . $db->quote($html) . ')')->execute();
    $zBazy = (string) $db->setQuery('SELECT tresc FROM ' . $tabela)->loadResult();
    $db->setQuery('DROP TEMPORARY TABLE ' . $tabela)->execute();
} catch (Throwable $blad) {
    echo '  (zapis ramki do tabeli utf8mb3: ' . $blad->getMessage() . ')' . PHP_EOL;
}

wynik('wiadomość: ramka wraca z tabeli utf8mb3 bez zmian', $zBazy === $html, 'z bazy: ' . var_export($zBazy === null ? null : mb_substr(strip_tags($zBazy), 0, 30), true));

// Wersję tekstową HikaShop robi z HTML i zamienia przy tym kod piktogramu z powrotem na znak.
// Klient ma go dostać, ale w kopii zapisywanej do historii nie może go być.
$tekst = strip_tags(hikashop_get('class.mail')->textVersion($html));

wynik('wiadomość: w wersji tekstowej dla klienta piktogram zostaje', str_contains($tekst, $piktogram . ' '));

$plikHistorii = JPATH_PLUGINS . '/hikashop/email_history/email_history_class.php';

if (is_file($plikHistorii)) {
    include_once $plikHistorii;

    // Zapis tą samą klasą, której używa HikaShop przy wysyłce: to ona wywołuje zdarzenie,
    // na które odpowiada zainstalowana wtyczka.
    $kopia = new stdClass();

    foreach (['sender_email', 'sender_name', 'recipient_email', 'recipient_name', 'reply_email', 'reply_name', 'cc_email', 'bcc_email', 'ref_id'] as $pole) {
        $kopia->{'email_log_' . $pole} = '';
    }

    $kopia->email_log_name      = $nazwaKopii;
    $kopia->email_log_subject   = 'Test wtyczki InPost';
    $kopia->email_log_body      = $html;
    $kopia->email_log_altbody   = $tekst;
    $kopia->email_log_params    = '{}';
    $kopia->email_log_date      = time();
    $kopia->email_log_published = 1;

    $zapisana = ['email_log_body' => null, 'email_log_altbody' => null];

    try {
        $idKopii = (int) (new hikashopPlg_email_historyClass())->save($kopia);

        $q = $pdo->prepare("SELECT email_log_body, email_log_altbody FROM {$prefix}hikashop_email_log WHERE email_log_id = :id");
        $q->execute([':id' => $idKopii]);
        $zapisana = $q->fetch(PDO::FETCH_ASSOC) ?: $zapisana;
    } catch (Throwable $blad) {
        echo '  (zapis kopii do historii HikaShopa: ' . $blad->getMessage() . ')' . PHP_EOL;
    }

    $tekstKopii = (string) $zapisana['email_log_altbody'];

    wynik('historia HikaShopa: część HTML wraca bez zmian, z piktogramem', $zapisana['email_log_body'] === $html);
    wynik(
        'historia HikaShopa: w części tekstowej nie ma „?” ani piktogramu',
        str_contains($tekstKopii, $kod) && !str_contains($tekstKopii, '?') && !$czterobajtowe($tekstKopii),
        'z bazy: ' . var_export(mb_substr($tekstKopii, 0, 30), true)
    );
    wynik('historia HikaShopa: poza piktogramem część tekstowa jest taka jak u klienta', $tekstKopii === str_replace($piktogram . ' ', '', $tekst));
} else {
    $pominiete++;
    echo '  (pominięto historię: w tej witrynie nie ma wtyczki „Historia e-maili” HikaShopa)' . PHP_EOL;
}

// Żądanie akcji przy zamówieniu z inną metodą dostawy.
$obce = clone $zamowienie;
$obce->order_shipping_method = 'manual';
$app->getInput()->set('inpost_action', 'release_pending');
$app->getInput()->set('order_id', $idShipx);
$ustawNumer($idShipx, 'pending:' . time());

$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$rysuj($w, $obce, 'order_back_show');

wynik('zamówienie z inną metodą dostawy: akcja wtyczki się nie wykonuje', str_starts_with((string) $numerPrzesylki($idShipx), 'pending:') && $w->przekierowania === []);

$ustawNumer($idShipx, null);

// „Utwórz przesyłkę” wysłane z formularza (np. z karty otwartej przed zmianą statusu): te same
// warunki co dla przycisku. Kontrola na końcu pokazuje, że ta sama akcja przy dobrym stanie działa.
$ustawStatus = static function (string $status) use ($pdo, $prefix, $idShipx): void {
    $pdo->prepare("UPDATE {$prefix}hikashop_order SET order_status = :s WHERE order_id = :id")->execute([':s' => $status, ':id' => $idShipx]);
};
$utworzZFormularza = static function (object $parametryMetody) use ($app, $idShipx, $kod, $orderClass, $rysuj): WtyczkaTestowa {
    $we = $app->getInput();
    $we->set('inpost_action', 'create_shipment');
    $we->set('order_id', $idShipx);
    $we->set('locker_name', $kod);
    $we->set('parcel_size', 'small');
    $we->post->set(Joomla\CMS\Session\Session::getFormToken(), '1');

    $w = nowaWtyczka();
    $w->parametryDostawy = $parametryMetody;
    $w->odpowiedziPost   = [(object) ['error' => 'validation_failed', '_httpCode' => 400]];
    $rysuj($w, $orderClass->get($idShipx), 'order_back_show');

    return $w;
};

$ustawStatus('cancelled');
$w = $utworzZFormularza($parametry);
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));
wynik('zamówienie anulowane: akcja z formularza nie tworzy przesyłki', $w->ileWywolan('POST') === 0, implode(', ', array_column($w->wywolaniaApi, 'adres')));
wynik('zamówienie anulowane: administrator czyta powód', str_contains($komunikaty, 'cancelled') && !str_contains($komunikaty, 'PLG_HIKASHOPSHIPPING'), $komunikaty);

$ustawStatus('confirmed');
$w = $utworzZFormularza((object) array_merge((array) $parametry, ['enable_shipx' => 0]));
$app->getMessageQueue(true);
wynik('ShipX wyłączony: akcja z formularza nie tworzy przesyłki', $w->ileWywolan('POST') === 0);

$w = $utworzZFormularza($parametry);
$app->getMessageQueue(true);
wynik('kontrola: przy potwierdzonym zamówieniu i włączonym ShipX ta sama akcja woła InPost', $w->ileWywolan('POST') === 1);

$app->getInput()->set('inpost_action', '');
$app->getInput()->set('order_id', 0);
$ustawNumer($idShipx, null);

// Zamówienie InPost bez punktu: w widoku zamówienia informacja, w wiadomości nic.
$pdo->prepare("UPDATE {$prefix}hikashop_order SET inpost_locker = NULL WHERE order_id = :id")->execute([':id' => $idShipx]);
$bezPunktu = $orderClass->get($idShipx);
$bezPunktu->order_shipping_params = new stdClass();

$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$html = $rysuj($w, $bezPunktu, 'order_back_show');
wynik('zamówienie bez punktu: widok zamówienia mówi, czego brakuje', str_contains($html, 'inpost_locker_missing') && !str_contains($html, 'PLG_HIKASHOPSHIPPING') && $zrownowazony($html), strip_tags($html));
wynik('zamówienie bez punktu: wiadomość bez tej informacji', $rysuj($w, $bezPunktu, 'email_notification_html') === '');

$pdo->prepare("UPDATE {$prefix}hikashop_order SET inpost_locker = :p WHERE order_id = :id")->execute([':p' => $paczkomat, ':id' => $idShipx]);

// --- 5. Dziennik debug ----------------------------------------------------

naglowek('5. Dziennik debug chroniony przed pobraniem z sieci');

mkdir($katalogLogow, 0775, true);
$staryPlik = $katalogLogow . '/inpost_hika_debug.log';
$nowyPlik  = $katalogLogow . '/inpost_hika_debug.php';
file_put_contents($staryPlik, "stary wpis z danymi odbiorcy\n");

$w = nowaWtyczka();
$w->plikDziennika = $nowyPlik;
$w->zapiszDebug('nowy wpis', ['a' => 1], (object) ['debug' => 1]);
$w->zapiszDebug('drugi wpis', null, (object) ['debug' => 1]);

$tresc = is_file($nowyPlik) ? (string) file_get_contents($nowyPlik) : '';

wynik('dziennik zaczyna się od blokady die()', str_starts_with($tresc, "#\n#<?php die('Forbidden.'); ?>\n"));
wynik('blokada jest w pliku tylko raz', substr_count($tresc, "die('Forbidden.')") === 1);
wynik('stary dziennik został przeniesiony', str_contains($tresc, 'stary wpis z danymi odbiorcy'));
wynik('nowe wpisy są dopisywane', str_contains($tresc, 'nowy wpis') && str_contains($tresc, 'drugi wpis'));
wynik('stary plik .log został usunięty', !is_file($staryPlik));

$wykonany = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($nowyPlik));
wynik('plik otwarty przez serwer PHP nie oddaje treści', $wykonany !== '' && !str_contains($wykonany, 'wpis'), $wykonany);

$w = nowaWtyczka();
$w->plikDziennika = $katalogLogow . '/wylaczony.php';
$w->zapiszDebug('nie powinno powstać', null, (object) ['debug' => 0]);
wynik('przy wyłączonym debugowaniu nic się nie zapisuje', !is_file($katalogLogow . '/wylaczony.php'));

// Limit rozmiaru: powyżej 2 MB zostaje jedna kopia .1.php, nowy dziennik znów od blokady die().
$blokada = "#\n#<?php die('Forbidden.'); ?>\n";
$kopiaDziennika = $katalogLogow . '/inpost_hika_debug.1.php';
file_put_contents($kopiaDziennika, $blokada . "najstarsza kopia\n");
file_put_contents($nowyPlik, $blokada . str_repeat('x', 2 * 1024 * 1024 + 10) . "\ntreść sprzed rotacji\n");
clearstatcache(); // zapis wyżej nie czyści pamięci stat() PHP, a wtyczka czyta rozmiar przez filesize()

$w = nowaWtyczka();
$w->plikDziennika = $nowyPlik;
$w->zapiszDebug('wpis po rotacji', null, (object) ['debug' => 1]);
$tresc = (string) file_get_contents($nowyPlik);
$trescKopii = (string) file_get_contents($kopiaDziennika);

wynik('za duży dziennik: nowy plik od blokady die() i z nowym wpisem', str_starts_with($tresc, $blokada) && str_contains($tresc, 'wpis po rotacji') && strlen($tresc) < 10000, (string) strlen($tresc));
wynik('za duży dziennik: poprzednia treść w kopii .1.php z blokadą', str_starts_with($trescKopii, $blokada) && str_contains($trescKopii, 'treść sprzed rotacji'));
wynik('za duży dziennik: zostaje jedna kopia', !str_contains($trescKopii, 'najstarsza kopia') && count((array) glob($katalogLogow . '/inpost_hika_debug*')) === 2);

// --- 6. Manifest i tłumaczenia -------------------------------------------

naglowek('6. Manifest i pliki językowe');

$manifest = simplexml_load_file(__DIR__ . '/../inpost_hika.xml');
$wersja   = trim((string) $manifest->version);
$nazwa    = trim((string) $manifest->name);

wynik('nazwa w manifeście jest dosłowna, nie kluczem językowym', $nazwa !== '' && !preg_match('/^[A-Z0-9_]+$/', $nazwa), $nazwa);

$nazwaWBazie = (string) $pdo->query("SELECT name FROM {$prefix}extensions WHERE type = 'plugin' AND folder = 'hikashopshipping' AND element = 'inpost_hika'")->fetchColumn();
wynik('zainstalowana wtyczka ma w bazie nazwę dosłowną', $nazwaWBazie === $nazwa, $nazwaWBazie);

foreach (['inpost_hika.php', 'services/provider.php', 'src/Extension/InpostHika.php'] as $plik) {
    $naglowekPliku = (string) file_get_contents(__DIR__ . '/../' . $plik, false, null, 0, 400);
    wynik('wersja w ' . $plik . ' zgodna z manifestem', str_contains($naglowekPliku, '@version     ' . $wersja));
}

// Znak BOM na początku pliku PHP trafia na wyjście przy każdym jego dołączeniu:
// do 4.2.21 miał go plik startowy wtyczki, więc każde żądanie z HikaShopem dostawało
// trzy niewidoczne bajty w treści strony.
$zBom = [];

foreach (['inpost_hika.php', 'services/provider.php', 'src/Extension/InpostHika.php', 'inpost_hika.xml'] as $plik) {
    if (str_starts_with((string) file_get_contents(__DIR__ . '/../' . $plik, false, null, 0, 3), "\xEF\xBB\xBF")) {
        $zBom[] = $plik;
    }
}

wynik('pliki wtyczki nie zaczynają się od znaku BOM', $zBom === [], implode(', ', $zBom));

ob_start();
include JPATH_PLUGINS . '/hikashopshipping/inpost_hika/inpost_hika.php';
$wyjscie = (string) ob_get_clean();
wynik('dołączenie pliku startowego niczego nie wypisuje', $wyjscie === '', bin2hex($wyjscie));

$kod_ = (string) file_get_contents(__DIR__ . '/../src/Extension/InpostHika.php');
preg_match_all('/PLG_HIKASHOPSHIPPING_INPOST_HIKA_[A-Z0-9_]*[A-Z0-9]/', $kod_, $trafienia);
$klucze = array_values(array_unique($trafienia[0]));

foreach (['pl-PL', 'en-GB'] as $jezyk) {
    $ini    = (string) file_get_contents(__DIR__ . '/../language/' . $jezyk . '/' . $jezyk . '.plg_hikashopshipping_inpost_hika.ini');
    $braki  = [];

    foreach ($klucze as $klucz) {
        // Klucze składane w kodzie (np. ..._SIZE_ + rozmiar) kończą się przedrostkiem.
        if (preg_match('/_(SIZE|ST|COURIER)$/', $klucz)) {
            continue;
        }

        // Plik angielski ma część starych wpisów bez przedrostka wtyczki: sprawdzamy w nim
        // tylko teksty dodane od 4.2.22 (rezerwacja, kasa, mapa).
        if ($jezyk === 'en-GB' && !preg_match('/_(PENDING|CREATE_UNKNOWN|RECREATE|ALERT_SELECT_POINT|INVALID_POINT|MAP_LOAD_FAILED|CLOSE_MAP|STATUS_NOT_ALLOWED|NO_LOCKER_ADMIN|DELIVERY_|COURIER_|LABEL_NO_FUNDS)/', $klucz)) {
            continue;
        }

        if (!preg_match('/^' . preg_quote($klucz, '/') . '=/m', $ini)) {
            $braki[] = $klucz;
        }
    }

    wynik('plik ' . $jezyk . ' ma wszystkie teksty używane w kodzie', $braki === [], implode(', ', $braki));
}

// --- 7. Serwer aktualizacji ------------------------------------------------

naglowek('7. Serwer aktualizacji, którego HikaShop nie przejmie');

// HikaShop uznaje za własny pierwszy serwer aktualizacji typu „extension”, którego adres
// zawiera słowo „hikashop”, i nadpisuje mu adres (helpers/update.php, addUpdateSite()).
$adresSerwera = trim((string) $manifest->updateservers->server);

wynik('manifest podaje serwer aktualizacji', str_starts_with($adresSerwera, 'https://'), $adresSerwera);
wynik('adres serwera aktualizacji nie zawiera dosłownie słowa „hikashop”', stripos($adresSerwera, 'hikashop') === false, $adresSerwera);

try {
    $odpowiedz = Joomla\CMS\Http\HttpFactory::getHttp()->get($adresSerwera, [], 20);
    $plikAkt   = @simplexml_load_string((string) $odpowiedz->getBody());

    wynik(
        'pod tym adresem jest plik aktualizacji tej wtyczki',
        $odpowiedz->getStatusCode() === 200 && $plikAkt !== false && (string) $plikAkt->update->element === 'inpost_hika',
        'HTTP ' . $odpowiedz->getStatusCode()
    );
} catch (Throwable $blad) {
    $pominiete++;
    echo '  POMINIĘTE pod tym adresem jest plik aktualizacji tej wtyczki (brak sieci: ' . $blad->getMessage() . ')' . PHP_EOL;
}

$idWtyczki   = (int) $pdo->query("SELECT extension_id FROM {$prefix}extensions WHERE type = 'plugin' AND folder = 'hikashopshipping' AND element = 'inpost_hika'")->fetchColumn();
$idHikashopa = (int) $pdo->query("SELECT extension_id FROM {$prefix}extensions WHERE type = 'component' AND element = 'com_hikashop'")->fetchColumn();

$serweryWtyczki = $pdo->query("
    SELECT s.update_site_id, s.location,
           (SELECT COUNT(*) FROM {$prefix}update_sites_extensions x WHERE x.update_site_id = s.update_site_id AND x.extension_id = {$idHikashopa}) AS wspolny
    FROM {$prefix}update_sites s
    JOIN {$prefix}update_sites_extensions p ON p.update_site_id = s.update_site_id
    WHERE p.extension_id = {$idWtyczki}
")->fetchAll(PDO::FETCH_ASSOC);

wynik('zainstalowana wtyczka ma jeden serwer aktualizacji z adresem z manifestu', count($serweryWtyczki) === 1 && ($serweryWtyczki[0]['location'] ?? '') === $adresSerwera, json_encode($serweryWtyczki));
wynik('serwer wtyczki nie jest współdzielony z komponentem HikaShop', count($serweryWtyczki) === 1 && (int) $serweryWtyczki[0]['wspolny'] === 0);

$wybranyPrzezHikashop = (int) $pdo->query("SELECT update_site_id FROM {$prefix}update_sites WHERE location LIKE '%hikashop%' AND type LIKE 'extension' LIMIT 1")->fetchColumn();
wynik('zapytanie, którym HikaShop szuka swojego serwera, nie trafia w serwer wtyczki', !in_array($wybranyPrzezHikashop, array_map(static fn ($s) => (int) $s['update_site_id'], $serweryWtyczki), true), 'trafia w ' . $wybranyPrzezHikashop);

// Stan zastany na starszych sklepach: wtyczka przypisana do serwera, do którego HikaShop
// dopiął swój komponent. Skrypt instalacyjny ma ją od niego odpiąć i nic więcej.
require_once __DIR__ . '/../script.php';

$pdo->prepare("INSERT INTO {$prefix}update_sites (name, type, location, enabled) VALUES ('Hikashop TEST', 'extension', :a, 0)")
    ->execute([':a' => 'https://example.invalid/' . $znacznik . '/przejety.xml']);
$przejety = (int) $pdo->lastInsertId();

$pdo->prepare("INSERT INTO {$prefix}update_sites (name, type, location, enabled) VALUES ('InPost TEST', 'extension', :a, 0)")
    ->execute([':a' => 'https://example.invalid/' . $znacznik . '/wlasny.xml']);
$wlasny = (int) $pdo->lastInsertId();

$pdo->exec("INSERT INTO {$prefix}update_sites_extensions (update_site_id, extension_id) VALUES ({$przejety}, {$idHikashopa}), ({$przejety}, {$idWtyczki}), ({$wlasny}, {$idWtyczki})");

register_shutdown_function(static function () use ($pdo, $prefix, $przejety, $wlasny): void {
    $pdo->exec("DELETE FROM {$prefix}update_sites_extensions WHERE update_site_id IN ({$przejety}, {$wlasny})");
    $pdo->exec("DELETE FROM {$prefix}update_sites WHERE update_site_id IN ({$przejety}, {$wlasny})");
});

$powiazany = static function (int $serwer, int $rozszerzenie) use ($pdo, $prefix): bool {
    return (int) $pdo->query("SELECT COUNT(*) FROM {$prefix}update_sites_extensions WHERE update_site_id = {$serwer} AND extension_id = {$rozszerzenie}")->fetchColumn() === 1;
};

$skrypt  = new PlgHikashopshippingInpost_hikaInstallerScript();
$odpiete = $skrypt->detachFromSharedUpdateSite();

wynik('skrypt odpina wtyczkę od serwera przejętego przez HikaShop', $odpiete === 1 && !$powiazany($przejety, $idWtyczki), 'odpięte: ' . $odpiete);
wynik('przejęty serwer i powiązanie HikaShopa zostają', $powiazany($przejety, $idHikashopa) && (int) $pdo->query("SELECT COUNT(*) FROM {$prefix}update_sites WHERE update_site_id = {$przejety}")->fetchColumn() === 1);
wynik('własny serwer wtyczki zostaje przypisany', $powiazany($wlasny, $idWtyczki));
wynik('drugie uruchomienie skryptu niczego już nie zmienia', $skrypt->detachFromSharedUpdateSite() === 0 && $powiazany($wlasny, $idWtyczki));
wynik('przed odinstalowaniem skrypt niczego nie rusza', $skrypt->preflight('uninstall', null) === true && $powiazany($wlasny, $idWtyczki));

// --- 8. Kurier pod adres ----------------------------------------------------

naglowek('8. Kurier pod adres (usługa standard i alkohol)');

$parametryKuriera = (object) array_merge((array) $parametry, [
    'delivery_type'  => 'courier_standard',
    'sending_method' => 'parcel_locker',
    'default_parcel_size' => 'medium',
    'courier_weight' => '3,5',
]);
$odmowaWalidacji = static fn (): object => (object) ['error' => 'validation_failed', '_httpCode' => 400];

$ustawNumer($idShipx, null);
$zamowienie = $orderClass->get($idShipx);

$w = nowaWtyczka();
$w->odpowiedziPost = [$odmowaWalidacji()];
$w->utworzKuriera($zamowienie, $parametryKuriera, []);
$app->getMessageQueue(true);
$dane = $w->danePost[0] ?? [];

wynik('kurier: usługa inpost_courier_standard', ($dane['service'] ?? null) === 'inpost_courier_standard', var_export($dane['service'] ?? null, true));
wynik(
    'kurier: adres odbiorcy z zamówienia',
    ($dane['receiver']['address'] ?? null) === ['city' => 'Testowo', 'post_code' => '00-001', 'country_code' => 'PL', 'line1' => 'Testowa 1'],
    json_encode($dane['receiver']['address'] ?? null, JSON_UNESCAPED_UNICODE)
);
wynik(
    'kurier: wymiary gabarytu B z domyślnego rozmiaru paczki, waga z ustawień metody (przecinek w wadze)',
    ($dane['parcels'] ?? null) === [['id' => '#1', 'dimensions' => ['length' => 380.0, 'width' => 640.0, 'height' => 190.0], 'weight' => ['amount' => 3.5]]],
    json_encode($dane['parcels'] ?? null)
);
wynik(
    'kurier: bez punktu i bez reference, numer zamówienia w comments',
    !isset($dane['custom_attributes']['target_point']) && !isset($dane['reference']) && ($dane['comments'] ?? '') === 'Zamówienie #' . $idShipx
);
wynik('kurier: nadanie w paczkomacie zamienione na odbiór przez kuriera', ($dane['custom_attributes']['sending_method'] ?? null) === 'dispatch_order');

// Wymiary wpisane przy zamówieniu wygrywają z gabarytem z ustawień metody; puste pola biorą gabaryt.
$w = nowaWtyczka();
$w->odpowiedziPost = [$odmowaWalidacji()];
$w->utworzKuriera($zamowienie, $parametryKuriera, ['length' => 600.0, 'width' => 0.0, 'height' => 0.0, 'weight' => 12.25]);
$app->getMessageQueue(true);

wynik(
    'kurier: wymiary z formularza zamówienia mają pierwszeństwo',
    ($w->danePost[0]['parcels'][0]['dimensions'] ?? null) === ['length' => 600.0, 'width' => 640.0, 'height' => 190.0]
        && ($w->danePost[0]['parcels'][0]['weight']['amount'] ?? null) === 12.25,
    json_encode($w->danePost[0]['parcels'] ?? null)
);

// Każdy gabaryt ma swoją wysokość; rozmiar spoza listy daje A.
foreach (['small' => 80.0, 'large' => 410.0, 'huge' => 80.0] as $rozmiar => $wysokosc) {
    $w = nowaWtyczka();
    $w->odpowiedziPost = [$odmowaWalidacji()];
    $w->utworzKuriera($zamowienie, (object) array_merge((array) $parametryKuriera, ['default_parcel_size' => $rozmiar]), []);
    $app->getMessageQueue(true);
    wynik("kurier: rozmiar „{$rozmiar}” daje wysokość {$wysokosc} mm", ($w->danePost[0]['parcels'][0]['dimensions'] ?? null) === ['length' => 380.0, 'width' => 640.0, 'height' => $wysokosc], json_encode($w->danePost[0]['parcels'] ?? null));
}

// Własne wymiary metody zastępują gabaryt, każde pole osobno; puste i błędne zostawiają gabaryt.
foreach ([
    'komplet'      => [['courier_length' => '400', 'courier_width' => '300', 'courier_height' => '150,5'], ['length' => 400.0, 'width' => 300.0, 'height' => 150.5]],
    'tylko wysokość' => [['courier_length' => '', 'courier_width' => 'abc', 'courier_height' => '330'], ['length' => 380.0, 'width' => 640.0, 'height' => 330.0]],
] as $opis => [$wlasne, $oczekiwane]) {
    $w = nowaWtyczka();
    $w->odpowiedziPost = [$odmowaWalidacji()];
    $w->utworzKuriera($zamowienie, (object) array_merge((array) $parametryKuriera, $wlasne), []);
    $app->getMessageQueue(true);
    wynik('kurier, własne wymiary metody (' . $opis . ') zamiast gabarytu B', ($w->danePost[0]['parcels'][0]['dimensions'] ?? null) === $oczekiwane, json_encode($w->danePost[0]['parcels'] ?? null));
}
$w = nowaWtyczka();
$w->parametryDostawy = (object) array_merge((array) $parametryKuriera, ['courier_height' => '330']);
wynik('kurier, własna wysokość metody: formularz zamówienia ją podpowiada', str_contains($rysuj($w, $zamowienie, 'order_back_show'), 'name="parcel_height" value="330"'));

// Bez wagi w ustawieniach (puste albo bzdura): 25 kg, limit gabarytu; formularz zamówienia podpowiada to samo.
foreach (['', 'abc', '0'] as $wagaUstawien) {
    $bezWagi                 = clone $parametryKuriera;
    $bezWagi->courier_weight = $wagaUstawien;
    $w = nowaWtyczka();
    $w->odpowiedziPost = [$odmowaWalidacji()];
    $w->utworzKuriera($zamowienie, $bezWagi, []);
    $app->getMessageQueue(true);
    wynik('kurier, waga w ustawieniach ' . var_export($wagaUstawien, true) . ': do InPost idzie 25 kg', ($w->danePost[0]['parcels'][0]['weight'] ?? null) === ['amount' => 25.0], json_encode($w->danePost[0]['parcels'] ?? null));
}
$w = nowaWtyczka();
$w->parametryDostawy = $bezWagi;
wynik('kurier bez wagi w ustawieniach, panel: pole wagi z 25', str_contains($rysuj($w, $zamowienie, 'order_back_show'), 'name="parcel_weight" value="25"'));

// Waga zamówienia z HikaShopa (12 win = 15,6 kg) wygrywa z wagą z ustawień metody; jednostki przeliczane na kg.
foreach ([['15.600', 'kg', 15.6], ['1300', 'g', 1.3], ['33.07', 'lb', 15.0], ['0', 'kg', 3.5], [null, null, 3.5]] as [$waga, $jednostka, $oczekiwana]) {
    $zWaga                    = clone $zamowienie;
    $zWaga->order_weight      = $waga;
    $zWaga->order_weight_unit = $jednostka;
    $w = nowaWtyczka();
    $w->odpowiedziPost = [$odmowaWalidacji()];
    $w->utworzKuriera($zWaga, $parametryKuriera, []);
    $app->getMessageQueue(true);
    wynik('kurier, waga zamówienia ' . var_export($waga, true) . ' ' . var_export($jednostka, true) . ': do InPost idzie ' . $oczekiwana . ' kg', ($w->danePost[0]['parcels'][0]['weight'] ?? null) === ['amount' => $oczekiwana], json_encode($w->danePost[0]['parcels'] ?? null));
}
$w = nowaWtyczka();
$w->parametryDostawy = $parametryKuriera;
$zWaga = clone $zamowienie;
$zWaga->order_weight = '15.600';
$zWaga->order_weight_unit = 'kg';
$html = $rysuj($w, $zWaga, 'order_back_show');
wynik('kurier, waga zamówienia: formularz podpowiada 15.6 zamiast wagi z ustawień', str_contains($html, 'name="parcel_weight" value="15.6"'));
wynik(
    'kurier, formularz: etykieta wagi bez dopisku z ustawień metody',
    str_contains($html, Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_COURIER_WEIGHT') . ': <input') && !str_contains($html, Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_COURIER_DEFAULT_WEIGHT'))
);
wynik('kurier, waga 15,6 kg: bez ostrzeżenia o wadze', !str_contains($html, 'inpost_courier_weight_warning'));

// Ostrzeżenie o wadze: powyżej 30 kg możliwa dopłata, powyżej 50 kg InPost paczki nie przyjmie.
foreach ([['30', null, ''], ['35.5', 'OVERSIZE', '35,5'], ['50', 'OVERSIZE', '50'], ['50.01', 'OVER_MAX', '50,01'], ['120', 'OVER_MAX', '120']] as [$waga, $klucz, $tekst]) {
    $zCiezka = clone $zamowienie;
    $zCiezka->order_weight = $waga;
    $zCiezka->order_weight_unit = 'kg';
    $w = nowaWtyczka();
    $w->parametryDostawy = $parametryKuriera;
    $htmlWagi = $rysuj($w, $zCiezka, 'order_back_show');
    $ok = $klucz === null
        ? !str_contains($htmlWagi, 'inpost_courier_weight_warning')
        : str_contains($htmlWagi, Text::sprintf('PLG_HIKASHOPSHIPPING_INPOST_HIKA_COURIER_WEIGHT_' . $klucz, $tekst))
            && substr_count($htmlWagi, 'inpost_courier_weight_warning') === 1;
    wynik('kurier, waga ' . $waga . ' kg: ' . ($klucz ?? 'bez ostrzeżenia'), $ok);
}

// Po odmowie InPost panel rysuje się w tym samym żądaniu: zostaje waga wpisana przez administratora.
$zCiezka = clone $zamowienie;
$zCiezka->order_weight = '54';
$zCiezka->order_weight_unit = 'kg';
$w = nowaWtyczka();
$w->parametryDostawy = $parametryKuriera;
$app->getInput()->set('parcel_weight', '50');
$htmlWagi = $rysuj($w, $zCiezka, 'order_back_show');
$app->getInput()->set('parcel_weight', null);
wynik(
    'kurier, po odmowie: formularz pokazuje wpisane 50 kg, nie 54 kg z zamówienia',
    str_contains($htmlWagi, 'name="parcel_weight" value="50"')
        && str_contains($htmlWagi, Text::sprintf('PLG_HIKASHOPSHIPPING_INPOST_HIKA_COURIER_WEIGHT_OVERSIZE', '50'))
);

$w = nowaWtyczka();
$w->odpowiedziPost = [$odmowaWalidacji()];
$w->utworzKuriera($zWaga, $parametryKuriera, ['weight' => 18.0]);
$app->getMessageQueue(true);
wynik('kurier, waga wpisana w formularzu wygrywa z wagą zamówienia', ($w->danePost[0]['parcels'][0]['weight'] ?? null) === ['amount' => 18.0], json_encode($w->danePost[0]['parcels'] ?? null));

// Usługa alkoholowa: ulica i numer domu osobno, bez sending_method i numeru paczki.
$parametryAlkohol                = clone $parametryKuriera;
$parametryAlkohol->delivery_type = 'courier_alcohol';
$w = nowaWtyczka();
$w->odpowiedziPost = [$odmowaWalidacji()];
$w->utworzKuriera($zamowienie, $parametryAlkohol, []);
$app->getMessageQueue(true);
$dane = $w->danePost[0] ?? [];

wynik('alkohol: usługa inpost_courier_alcohol', ($dane['service'] ?? null) === 'inpost_courier_alcohol');
wynik(
    'alkohol: ulica i numer domu osobno',
    ($dane['receiver']['address']['street'] ?? null) === 'Testowa' && ($dane['receiver']['address']['building_number'] ?? null) === '1' && !isset($dane['receiver']['address']['line1']),
    json_encode($dane['receiver']['address'] ?? null, JSON_UNESCAPED_UNICODE)
);
wynik('alkohol: bez sending_method i bez numeru paczki', !isset($dane['custom_attributes']) && !isset($dane['parcels'][0]['id']), json_encode($dane));

// Odpowiedzi sandboxu ShipX (17.12.2026) dla konta bez umowy kurierskiej i bez usługi alkoholowej.
$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['status' => 400, 'error' => 'missing_trucker_id', 'message' => 'trucker_ID_is_not_set_for_organization', '_httpCode' => 400]];
$w->utworzKuriera($zamowienie, (object) array_merge((array) $parametryKuriera, ['api_mode' => 'production']), []);
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));
wynik('produkcja, konto bez umowy kurierskiej: zrozumiały komunikat', str_contains($komunikaty, 'umowy na przesyłki kurierskie'), $komunikaty);
wynik('produkcja, konto bez umowy kurierskiej: bez drugiej próby jako C2C', $w->ileWywolan('POST') === 1);

// W sandboxie ta sama przesyłka idzie drugi raz jako C2C; inna odmowa nie uruchamia drugiej próby.
$w = nowaWtyczka();
$w->odpowiedziPost = [
    (object) ['status' => 400, 'error' => 'missing_trucker_id', '_httpCode' => 400],
    (object) ['id' => 5559001, 'status' => 'created', '_httpCode' => 201],
];
$w->utworzKuriera($zamowienie, $parametryKuriera, []);
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));
wynik(
    'sandbox bez umowy kurierskiej: druga próba to te same dane jako C2C',
    count($w->danePost) === 2 && $w->danePost[1] === array_merge($w->danePost[0], ['service' => 'inpost_courier_c2c']),
    json_encode($w->danePost, JSON_UNESCAPED_UNICODE)
);
wynik('sandbox bez umowy kurierskiej: numer przesyłki C2C zapisany', (string) $numerPrzesylki($idShipx) === '5559001');
wynik('sandbox bez umowy kurierskiej: panel mówi o C2C, bez błędu o umowie', str_contains($komunikaty, Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_COURIER_SANDBOX_C2C')) && !str_contains($komunikaty, 'trucker ID'), $komunikaty);
$ustawNumer($idShipx, null);

$w = nowaWtyczka();
$w->odpowiedziPost = [$odmowaWalidacji()];
$w->utworzKuriera($zamowienie, $parametryKuriera, []);
$app->getMessageQueue(true);
wynik('sandbox, inna odmowa: bez drugiej próby jako C2C', $w->ileWywolan('POST') === 1);

$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['status' => 400, 'error' => 'validation_failed', 'details' => (object) ['service' => ['unavailable']], '_httpCode' => 400]];
$w->utworzKuriera($zamowienie, $parametryAlkohol, []);
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));
wynik('usługa niedostępna na koncie: zrozumiały komunikat', str_contains($komunikaty, 'nie jest dostępna na tym koncie'), $komunikaty);

// Odpowiedź ShipX z 18.12.2026 (paczka 54 kg, w sandboxie wysłana jako C2C).
$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['status' => 400, 'error' => 'validation_failed', 'details' => (object) ['parcels' => [(object) ['#1' => (object) ['dimensions' => ['parcel_is_too_large_or_too_heavy']]]]], '_httpCode' => 400]];
$w->utworzKuriera($zamowienie, $parametryKuriera, ['weight' => 54.0]);
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));
wynik('paczka za duża albo za ciężka: komunikat z limitem 50 kg i 25 kg w sandboxie', str_contains($komunikaty, 'za dużą albo za ciężką') && str_contains($komunikaty, '25 kg'), $komunikaty);
wynik('po odmowie usługi rezerwacja jest zwolniona', $numerPrzesylki($idShipx) === null);

$w = nowaWtyczka();
$przypadki = [
    'Długa 5'              => ['Długa', '5'],
    'Długa 5 / 3'          => ['Długa', '5 / 3'],
    'Kwiatowa 5a/12'       => ['Kwiatowa', '5a/12'],
    '3 Maja 15 m. 2'       => ['3 Maja', '15 m. 2'],
    'ul. 11 Listopada 5'   => ['ul. 11 Listopada', '5'],
    'Al. Jana Pawła II 10' => ['Al. Jana Pawła II', '10'],
];

foreach ($przypadki as $ulica => [$oczekiwanaUlica, $oczekiwanyNumer]) {
    $a = $w->adresOdbiorcy((object) ['address_street' => $ulica, 'address_city' => 'Testowo', 'address_post_code' => '00001'], 'inpost_courier_alcohol');
    wynik(
        'alkohol: „' . $ulica . '” → „' . $oczekiwanaUlica . '” + „' . $oczekiwanyNumer . '”',
        ($a['street'] ?? null) === $oczekiwanaUlica && ($a['building_number'] ?? null) === $oczekiwanyNumer,
        json_encode($a, JSON_UNESCAPED_UNICODE)
    );
}

$a = $w->adresOdbiorcy((object) ['address_street' => 'Wólka', 'address_street2' => '12', 'address_city' => 'Testowo', 'address_post_code' => '00-001'], 'inpost_courier_alcohol');
wynik('alkohol: numer z drugiej linii, gdy w ulicy go nie ma', ($a['street'] ?? null) === 'Wólka' && ($a['building_number'] ?? null) === '12', json_encode($a, JSON_UNESCAPED_UNICODE));

// Ulica bez numeru: przesyłki z niepełnym adresem nie wysyłamy. Ulicę wpisuje klient,
// więc znaczniki HTML z niej nie mogą trafić do komunikatu w zapleczu.
$pdo->prepare("UPDATE {$prefix}hikashop_address SET address_street = 'Wólka <b>dom</b>' WHERE address_id = :id")->execute([':id' => $idAdresu]);
$w = nowaWtyczka();
$w->odpowiedziPost = [$odmowaWalidacji()];
$w->utworzKuriera($zamowienie, $parametryAlkohol, []);
$komunikaty = implode(' | ', array_map(static fn ($k) => (string) $k['message'], $app->getMessageQueue(true)));
$pdo->prepare("UPDATE {$prefix}hikashop_address SET address_street = 'Testowa 1' WHERE address_id = :id")->execute([':id' => $idAdresu]);

wynik('alkohol, ulica bez numeru: InPost nie jest wołany', $w->ileWywolan('POST') === 0);
wynik('alkohol, ulica bez numeru: administrator czyta o adresie', str_contains($komunikaty, Text::sprintf('PLG_HIKASHOPSHIPPING_INPOST_HIKA_COURIER_NO_ADDRESS', 'Wólka &lt;b&gt;dom&lt;/b&gt;')), $komunikaty);
wynik('alkohol, ulica bez numeru: HTML z adresu nie trafia do komunikatu', !str_contains($komunikaty, '<b>'), $komunikaty);

// Panel zamówienia: formularz z wymiarami, bez ramki i ostrzeżenia o paczkomacie.
$w = nowaWtyczka();
$w->parametryDostawy = $parametryKuriera;
$html = $rysuj($w, $zamowienie, 'order_back_show');

wynik('kurier, panel: formularz z wymiarami zamiast rozmiaru A/B/C', str_contains($html, 'create_shipment') && str_contains($html, 'name="parcel_weight" value="3.5"') && str_contains($html, 'name="parcel_height" value="190"') && !str_contains($html, 'parcel_size'));
$gabaryt = static fn (string $rozmiar): string => '<option value="' . htmlspecialchars(json_encode(WtyczkaTestowa::PARCEL_SIZE_DIMENSIONS[$rozmiar]), ENT_QUOTES, 'UTF-8') . '"';
wynik('kurier, panel: lista gabarytów, zaznaczony rozmiar z ustawień metody', str_contains($html, $gabaryt('medium') . ' selected>') && str_contains($html, $gabaryt('small') . '>') && str_contains($html, $gabaryt('large') . '>'));
wynik('kurier, panel: lista gabarytów niczego nie wysyła (bez name)', (bool) preg_match('/<select onchange="[^"]*parcel_/', $html) && !preg_match('/<select[^>]*name=/', $html));
wynik('kurier, panel: bez ramki i bez ostrzeżenia o paczkomacie', !str_contains($html, 'inpost_locker_info') && !str_contains($html, 'inpost_locker_missing'));
wynik('kurier, panel: podpowiedź, żeby sprawdzić wymiary i wagę gotowej paczki', str_contains($html, Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_COURIER_CHECK_PARCEL')));
wynik('kurier, panel: znaczniki div są zrównoważone', $zrownowazony($html));

$w = nowaWtyczka();
$w->parametryDostawy = $parametryKuriera;
wynik('kurier, wiadomość: wtyczka niczego nie dopisuje', $rysuj($w, $zamowienie, 'email_notification_html') === '');

// Kasa: metoda kurierska (tymczasowa, nieopublikowana kopia metody InPost).
$metoda = $pdo->query("SELECT * FROM {$prefix}hikashop_shipping WHERE shipping_id = {$idMetody}")->fetch(PDO::FETCH_ASSOC);
unset($metoda['shipping_id']);
$metoda['shipping_name']      = 'TEST kurier ' . $znacznik;
$metoda['shipping_published'] = 0;
$metoda['shipping_params']    = serialize((object) ['delivery_type' => 'courier_standard']);
$pdo->prepare(
    "INSERT INTO {$prefix}hikashop_shipping (" . implode(', ', array_keys($metoda)) . ') VALUES (:' . implode(', :', array_keys($metoda)) . ')'
)->execute($metoda);
$idKuriera = (int) $pdo->lastInsertId();

register_shutdown_function(static function () use ($pdo, $prefix, $idKuriera): void {
    $pdo->prepare("DELETE FROM {$prefix}hikashop_shipping WHERE shipping_id = :id")->execute([':id' => $idKuriera]);
});

$app->setUserState('hikashop.inpost_locker', $paczkomat);
$kurierskie                    = $budujZamowienie();
$kurierskie->order_shipping_id = $idKuriera;
[$idKurierskiego, $wierszKurierski] = $zapiszZamowienie($kurierskie);
$app->getMessageQueue(true);

wynik('kasa, kurier: zamówienie bez punktu odbioru powstaje', $idKurierskiego > 0);
$kurierWKolumnie = Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_ORDER_FIELD_COURIER');
wynik(
    'kasa, kurier: zamówienie bez paczkomatu z sesji, w kolumnie „Dostawa InPost” typ dostawy',
    ($wierszKurierski['inpost_locker'] ?? null) === $kurierWKolumnie && !str_contains((string) $wierszKurierski['order_shipping_params'], $kod),
    json_encode($wierszKurierski, JSON_UNESCAPED_UNICODE)
);

if ($idKurierskiego > 0) {
    // HikaShop podaje metody jako listę numerowaną od zera (classes/cart.php): wtyczka musi
    // znaleźć swoją po shipping_id. Druga próba (paczkomat) pokazuje, że test umie upaść.
    $lockerZamowienia = static function (int $id) use ($pdo, $prefix) {
        $q = $pdo->prepare("SELECT inpost_locker FROM {$prefix}hikashop_order WHERE order_id = :id");
        $q->execute([':id' => $id]);

        return $q->fetchColumn();
    };
    $metodyKoszyka = static fn (string $typ): array => [
        (object) ['shipping_id' => $idMetody, 'shipping_params' => (object) ['delivery_type' => 'locker']],
        (object) ['shipping_id' => $idKuriera, 'shipping_params' => (object) ['delivery_type' => $typ]],
    ];

    $app->setUserState('hikashop.inpost_locker', $paczkomat);
    $doPotwierdzenia = $orderClass->get($idKurierskiego);
    $metody          = $metodyKoszyka('courier_standard');
    nowaWtyczka()->onAfterOrderConfirm($doPotwierdzenia, $metody, $idKuriera);

    wynik('potwierdzenie, kurier: paczkomat z sesji nie trafia do zamówienia', $lockerZamowienia($idKurierskiego) === $kurierWKolumnie);

    $doPotwierdzenia = $orderClass->get($idKurierskiego);
    $metody          = $metodyKoszyka('locker');
    nowaWtyczka()->onAfterOrderConfirm($doPotwierdzenia, $metody, $idKuriera);

    wynik('potwierdzenie, paczkomat: ten sam przebieg zapisuje punkt (kontrola testu)', $lockerZamowienia($idKurierskiego) === $paczkomat);

    // Zamówienie kurierskie sprzed 4.3.1 (pusta kolumna): panel uzupełnia, wiadomość nie.
    $wyczysc = static fn () => $pdo->prepare("UPDATE {$prefix}hikashop_order SET inpost_locker = NULL WHERE order_id = :id")->execute([':id' => $idKurierskiego]);
    $wyczysc();
    $rysuj(nowaWtyczka(), $orderClass->get($idKurierskiego), 'email_notification_html');
    wynik('kurier, stara pusta kolumna: wiadomość jej nie uzupełnia (kontrola testu)', $lockerZamowienia($idKurierskiego) === null);
    $rysuj(nowaWtyczka(), $orderClass->get($idKurierskiego), 'order_back_show');
    wynik('kurier, stara pusta kolumna: otwarcie w panelu wpisuje typ dostawy', $lockerZamowienia($idKurierskiego) === $kurierWKolumnie);
}

$app->setUserState('hikashop.inpost_locker', '');

// --- 9. Ustawienia metody ---------------------------------------------------

naglowek('9. Ustawienia metody: wartości domyślne, ustawienia z metody zamówienia, aktualizacja wtyczki');

$domyslna = new stdClass();
$w        = nowaWtyczka();
$w->getShippingDefaultValues($domyslna);
$ust = $domyslna->shipping_params;

wynik(
    'nowa metoda: paczkomat, ShipX wyłączony, produkcja, gabaryt A, nadanie w paczkomacie, debug wyłączony',
    $domyslna->shipping_type === 'inpost_hika' && $ust->delivery_type === 'locker' && (int) $ust->enable_shipx === 0
        && $ust->api_mode === 'production' && $ust->default_parcel_size === 'small' && $ust->sending_method === 'parcel_locker' && (int) $ust->debug === 0,
    json_encode($ust)
);
wynik('nowa metoda: bez tokenu i ID organizacji', $ust->shipx_token === '' && $ust->shipx_organization_id === '');

$spozaListy = [];

foreach ($w->pluginConfig as $klucz => $definicja) {
    if (($definicja[1] ?? '') === 'list' && isset($ust->$klucz) && !isset($definicja[2][$ust->$klucz])) {
        $spozaListy[] = $klucz . '=' . $ust->$klucz;
    }
}

wynik('każda wartość domyślna listy jest jedną z opcji w ustawieniach', $spozaListy === [], implode(', ', $spozaListy));

// Ustawienia czytane z bazy (bez podstawienia): z metody, którą wybrano w zamówieniu.
$ustawieniaZBazy = static function (int $idMetodyDostawy) use ($pdo, $prefix) {
    $q = $pdo->prepare("SELECT shipping_params FROM {$prefix}hikashop_shipping WHERE shipping_id = :id");
    $q->execute([':id' => $idMetodyDostawy]);
    $surowe = $q->fetchColumn();

    return $surowe ? unserialize($surowe) : null;
};

$w = nowaWtyczka();
wynik('zamówienie kurierskie: ustawienia jego metody, także nieopublikowanej', ($w->parametryMetody((object) ['order_shipping_id' => $idKuriera])->delivery_type ?? '') === 'courier_standard');
wynik('zamówienie paczkomatowe: ustawienia swojej metody, nie kurierskiej', $w->parametryMetody((object) ['order_shipping_id' => $idMetody]) == $ustawieniaZBazy($idMetody));

$najstarsza = (int) $pdo->query("SELECT shipping_id FROM {$prefix}hikashop_shipping WHERE shipping_type = 'inpost_hika' AND shipping_published = 1 ORDER BY shipping_id LIMIT 1")->fetchColumn();
wynik('zamówienie bez metody: ustawienia najstarszej opublikowanej metody InPost', $w->parametryMetody((object) ['order_shipping_id' => 0]) == ($najstarsza > 0 ? $ustawieniaZBazy($najstarsza) : new stdClass()));

$obcaMetoda = (int) $pdo->query("SELECT shipping_id FROM {$prefix}hikashop_shipping WHERE shipping_type <> 'inpost_hika' LIMIT 1")->fetchColumn();
if ($obcaMetoda > 0) {
    wynik('metoda innej wtyczki nie jest czytana jako ustawienia InPost', $w->parametryMetody((object) ['order_shipping_id' => $obcaMetoda]) == $ustawieniaZBazy($najstarsza));
}

$w = nowaWtyczka();
$w->parametryDostawy = (object) array_merge((array) $parametry, ['delivery_type' => 'dron']);
$html = $rysuj($w, $orderClass->get($idShipx), 'order_back_show');
wynik('nieznany typ dostawy (i metody sprzed 4.3.0) działa jak paczkomat', str_contains($html, 'inpost_locker_info') && str_contains($html, 'name="parcel_size"'));

$w = nowaWtyczka();
$w->parametryDostawy = (object) array_merge((array) $parametry, ['shipx_token' => '', 'shipx_organization_id' => '']);
$html = $rysuj($w, $orderClass->get($idShipx), 'order_back_show');
wynik('ShipX włączony bez tokenu: informacja o konfiguracji zamiast formularza, bez wywołań API', str_contains($html, Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_API_NOT_CONFIGURED')) && !str_contains($html, 'create_shipment') && $w->wywolaniaApi === [] && $zrownowazony($html));

$ustawieniaMetod = static fn (): array => $pdo->query("SELECT shipping_id, shipping_params, shipping_published FROM {$prefix}hikashop_shipping WHERE shipping_type = 'inpost_hika' ORDER BY shipping_id")->fetchAll(PDO::FETCH_ASSOC);
$przedAktualizacja = $ustawieniaMetod();
$skrypt->preflight('update', null);
wynik('aktualizacja wtyczki (skrypt instalacyjny) nie zmienia ustawień metod', $ustawieniaMetod() === $przedAktualizacja);

// --- 10. Kasa ---------------------------------------------------------------

naglowek('10. Kasa: mapa przy paczkomacie, bez mapy przy kurierze, bez wywołań ShipX');

if ($app->getDocument() === null) {
    $app->loadDocument(); // bez execute() aplikacja nie ma dokumentu, a wtyczka dodaje do niego skrypt mapy
}

$tokenSekret = 'SEKRET-SHIPX-' . $znacznik;
$stawka      = static fn (int $id, string $typ, array $ustawienia): object => (object) [
    'shipping_id' => $id, 'shipping_type' => $typ, 'shipping_price' => 9.99, 'shipping_warehouse_id' => 0, 'shipping_params' => (object) $ustawienia,
];
$stawki = [
    'paczkomat' => $stawka($idMetody, 'inpost_hika', ['delivery_type' => 'locker', 'geowidget_api' => 'v5', 'geowidget_token' => 'token-mapy', 'shipx_token' => $tokenSekret]),
    'kurier'    => $stawka($idKuriera, 'inpost_hika', ['delivery_type' => 'courier_standard', 'shipx_token' => $tokenSekret]),
    'inna'      => $stawka($idMetody + 1000, 'manual', []),
];

$app->setUserState('hikashop.inpost_locker', 'KRA010M - Ul. "Cicha" & <b>5</b>, Kraków');
$koszyk = (object) ['cart_id' => 0];
$bez    = [];
$wiad   = [];
$w      = nowaWtyczka();
$w->onShippingDisplay($koszyk, $bez, $stawki, $wiad);
$widzet  = (string) ($stawki['paczkomat']->custom_html ?? '');
$skrypty = implode("\n", array_merge([], ...array_values(array_map('array_values', $app->getDocument()->_script))));

wynik('paczkomat: wybór punktu z polem w nazwie, którą czyta HikaShop', str_contains($widzet, 'name="checkout[shipping][custom][0][' . $idMetody . '][inpost_locker]"'));
wynik('paczkomat: HikaShop nie porównuje HTML widżetu przy zapisie kroku', ($stawki['paczkomat']->custom_html_ignore_cache ?? false) === true && ($stawki['paczkomat']->custom_html_no_btn ?? false) === true);
wynik('paczkomat: skrypt mapy dodany do strony', str_contains($skrypty, "var widgetId = 'inpost_widget_" . $idMetody . "';"));
wynik('kurier: bez mapy, bez pola punktu i bez skryptu', !isset($stawki['kurier']->custom_html) && !str_contains($skrypty, "'inpost_widget_" . $idKuriera . "'"));
wynik('metoda innej wtyczki: bez zmian', !isset($stawki['inna']->custom_html));
wynik('ceny metod bez zmian', array_map(static fn ($s) => $s->shipping_price, $stawki) === ['paczkomat' => 9.99, 'kurier' => 9.99, 'inna' => 9.99]);
wynik('wybrany punkt w kasie jako tekst (cudzysłów, &, bez znaczników)', str_contains($widzet, 'Ul. &quot;Cicha&quot; &amp; 5, Kraków') && !str_contains($widzet, '"Cicha"') && !str_contains($widzet, '<b>'));
wynik('token ShipX nie trafia do kasy', !str_contains($widzet . $skrypty, $tokenSekret));

$w->onShippingDisplay($koszyk, $bez, $stawki, $wiad);
wynik('ponowne przeliczenie kasy: nadal jeden widżet', substr_count((string) $stawki['paczkomat']->custom_html, 'class="inpost-hika-widget"') === 1);

$doKasy = $budujZamowienie();
$do     = true;
$w->onBeforeOrderCreate($doKasy, $do);
wynik('kasa i składanie zamówienia nie wołają ShipX', $w->wywolaniaApi === [] && $do === true);

$app->setUserState('hikashop.inpost_locker', '');
kolejka();

// --- 11. Dane przesyłki dla ShipX --------------------------------------------

naglowek('11. Dane przesyłki: odbiorca, nadawca, telefon, gabaryt, sposób nadania, brakujące dane');

$ustawNumer($idShipx, null);
$zamowienie = $orderClass->get($idShipx);
$email      = 'test-inpost-' . $znacznik . '@example.invalid';
$adresPrzed = $pdo->query("SELECT address_street, address_street2, address_city, address_post_code, address_telephone FROM {$prefix}hikashop_address WHERE address_id = {$idAdresu}")->fetch(PDO::FETCH_ASSOC);
$zmienAdres = static function (array $pola) use ($pdo, $prefix, $idAdresu): void {
    foreach ($pola as $pole => $wartosc) {
        $pdo->prepare("UPDATE {$prefix}hikashop_address SET {$pole} = :w WHERE address_id = :id")->execute([':w' => $wartosc, ':id' => $idAdresu]);
    }
};

// Każda próba kończy się odmową InPost, więc rezerwacja wraca i można próbować dalej.
$wyslij = static function (object $ustawienia, string $rozmiar = 'small', ?string $punkt = null, ?object $zam = null) use ($orderClass, $idShipx, $kod, $odmowaWalidacji): array {
    $w = nowaWtyczka();
    $w->odpowiedziPost = [$odmowaWalidacji()];
    $w->utworz($zam ?? $orderClass->get($idShipx), $punkt ?? $kod, $ustawienia, $rozmiar);

    return [$w, $w->danePost[0] ?? [], kolejka()];
};

[$w, $dane] = $wyslij($parametry);
wynik('odbiorca: imię, nazwisko, e-mail i telefon z adresu, bez pustej firmy', ($dane['receiver'] ?? null) === ['first_name' => 'Jan', 'last_name' => 'Testowy', 'email' => $email, 'phone' => '600100200'], json_encode($dane['receiver'] ?? null));
wynik('paczkomat: usługa, numer zamówienia i adres API organizacji', ($dane['service'] ?? '') === 'inpost_locker_standard' && ($dane['reference'] ?? '') === 'Zamówienie #' . $idShipx && ($w->wywolaniaApi[0]['adres'] ?? '') === '/v1/organizations/1/shipments');
wynik('paczkomat: tylko pola trybu uproszczonego ShipX (bez pobrania i ubezpieczenia)', array_keys($dane) === ['receiver', 'parcels', 'service', 'reference', 'custom_attributes'], implode(', ', array_keys($dane)));
wynik('niepełne dane nadawcy: sender pominięty, InPost bierze dane organizacji', !isset($dane['sender']));

$zNadawca = (object) array_merge((array) $parametry, [
    'sender_name' => 'Anna Maria Nowak', 'sender_company' => 'Sklep Testowy', 'sender_email' => 'nadawca@example.invalid', 'sender_phone' => '+48 501 502 503',
    'sender_street' => 'Nadawcza', 'sender_building' => '7/2', 'sender_city' => 'Kraków', 'sender_postcode' => '30001',
]);
[, $dane] = $wyslij($zNadawca);
wynik(
    'nadawca: imię i nazwisko rozdzielone, telefon i kod pocztowy w formacie ShipX',
    ($dane['sender'] ?? null) === [
        'company_name' => 'Sklep Testowy', 'first_name' => 'Anna', 'last_name' => 'Maria Nowak', 'email' => 'nadawca@example.invalid', 'phone' => '501502503',
        'address' => ['street' => 'Nadawcza', 'building_number' => '7/2', 'city' => 'Kraków', 'post_code' => '30-001', 'country_code' => 'PL'],
    ],
    json_encode($dane['sender'] ?? null, JSON_UNESCAPED_UNICODE)
);
[, $dane] = $wyslij((object) array_merge((array) $zNadawca, ['sender_phone' => '12 34']));
wynik('nadawca z błędnym telefonem: sender pominięty, przesyłka idzie dalej', !isset($dane['sender']) && isset($dane['receiver']));

foreach (['+48 600 100 200', '0048600100200', '0600100200', '600-100-200'] as $telefon) {
    $zmienAdres(['address_telephone' => $telefon]);
    [, $dane] = $wyslij($parametry);
    wynik('telefon odbiorcy „' . $telefon . '” → 600100200', ($dane['receiver']['phone'] ?? null) === '600100200', var_export($dane['receiver']['phone'] ?? null, true));
}

$zmienAdres(['address_telephone' => '12345']);
[$w, , $k] = $wyslij($parametry);
$zmienAdres(['address_telephone' => $adresPrzed['address_telephone']]);
wynik('telefon, którego nie da się sprowadzić do 9 cyfr: InPost nie jest wołany, błąd o telefonie', $w->ileWywolan('POST') === 0 && str_contains($k['tekst'], 'numeru telefonu') && $k['typy'] === ['error'], $k['tekst']);

$sredni = (object) array_merge((array) $parametry, ['default_parcel_size' => 'medium']);
[, $dane] = $wyslij($sredni, 'large');
wynik('gabaryt wybrany przy zamówieniu (C) ma pierwszeństwo', ($dane['parcels'] ?? null) === [['template' => 'large']]);
[, $dane] = $wyslij($sredni, 'xlarge');
wynik('gabaryt spoza A/B/C: domyślny z ustawień metody (B)', ($dane['parcels'] ?? null) === [['template' => 'medium']]);
[, $dane] = $wyslij((object) array_merge((array) $parametry, ['default_parcel_size' => 'huge']), '');
wynik('zły gabaryt i zły domyślny: A', ($dane['parcels'] ?? null) === [['template' => 'small']]);

foreach (['pop' => 'pop', 'dispatch_order' => 'dispatch_order', 'teleport' => 'parcel_locker'] as $sposob => $oczekiwany) {
    [, $dane] = $wyslij((object) array_merge((array) $parametry, ['sending_method' => $sposob]));
    wynik('paczkomat, sposób nadania „' . $sposob . '” → ' . $oczekiwany, ($dane['custom_attributes']['sending_method'] ?? '') === $oczekiwany);
}

[$w, , $k] = $wyslij($parametry, 'small', '');
wynik('paczkomat bez kodu punktu: InPost nie jest wołany, administrator czyta powód', $w->ileWywolan('POST') === 0 && str_contains($k['tekst'], 'brak kodu paczkomatu'), $k['tekst']);

$bezAdresu                            = clone $zamowienie;
$bezAdresu->order_shipping_address_id = 0;
[$w, , $k] = $wyslij($parametry, 'small', null, $bezAdresu);
wynik('zamówienie bez adresu dostawy: InPost nie jest wołany, administrator czyta powód', $w->ileWywolan('POST') === 0 && str_contains($k['tekst'], 'adresu dostawy'), $k['tekst']);
wynik('po próbach z brakującymi danymi zamówienie nie jest zarezerwowane', $numerPrzesylki($idShipx) === null);

$zmienAdres(['address_street' => 'Żółkiewskiego 7', 'address_street2' => 'klatka B', 'address_city' => 'Łódź']);
$w = nowaWtyczka();
$w->odpowiedziPost = [$odmowaWalidacji()];
$w->utworzKuriera($zamowienie, $parametryKuriera, []);
kolejka();
$dane = $w->danePost[0] ?? [];
$zmienAdres($adresPrzed);
wynik('kurier: polskie znaki i druga linia adresu bez zmian', ($dane['receiver']['address'] ?? null) === ['city' => 'Łódź', 'post_code' => '00-001', 'country_code' => 'PL', 'line1' => 'Żółkiewskiego 7', 'line2' => 'klatka B'], json_encode($dane['receiver']['address'] ?? null, JSON_UNESCAPED_UNICODE));
wynik('kurier: e-mail i telefon odbiorcy', ($dane['receiver']['email'] ?? '') === $email && ($dane['receiver']['phone'] ?? '') === '600100200');

foreach (['address_city' => '', 'address_post_code' => 'ABC'] as $pole => $wartosc) {
    $zmienAdres([$pole => $wartosc]);
    $w = nowaWtyczka();
    $w->utworzKuriera($zamowienie, $parametryKuriera, []);
    $k = kolejka();
    $zmienAdres($adresPrzed);
    wynik('kurier, ' . $pole . ' = „' . $wartosc . '”: InPost nie jest wołany, błąd o adresie', $w->ileWywolan('POST') === 0 && $k['tekst'] === Text::sprintf('PLG_HIKASHOPSHIPPING_INPOST_HIKA_COURIER_NO_ADDRESS', 'Testowa 1') && $k['typy'] === ['error'], $k['tekst']);
}

$w = nowaWtyczka();
$w->odpowiedziPost = [(object) ['id' => 778001, 'tracking_number' => 'TRK' . $znacznik, '_httpCode' => 201]];
$w->utworz($zamowienie, $kod, $parametry);
$k = kolejka();
$numerNadania = static function (int $id) use ($pdo, $prefix) {
    return $pdo->query("SELECT inpost_tracking_number FROM {$prefix}hikashop_order WHERE order_id = {$id}")->fetchColumn();
};
wynik('po utworzeniu: numer nadania z odpowiedzi zapisany', $numerNadania($idShipx) === 'TRK' . $znacznik);
wynik('po utworzeniu: komunikat sukcesu i powrót do zamówienia', $k['typy'] === ['success'] && $w->przekierowania === [$idShipx], $k['tekst']);

// --- 12. Etykieta -----------------------------------------------------------

naglowek('12. Etykieta: format, brak przesyłki, PDF');

$stanZamowienia = static fn (): array => $pdo->query("SELECT inpost_locker, inpost_shipment_id, inpost_tracking_number, order_status FROM {$prefix}hikashop_order WHERE order_id = {$idShipx}")->fetch(PDO::FETCH_ASSOC);
$przedEtykieta  = $stanZamowienia();
$zamowienie     = $orderClass->get($idShipx);

foreach (['A6' => 'A6', 'normal' => 'normal', 'A5' => 'normal', '' => 'normal'] as $typ => $oczekiwany) {
    $w = nowaWtyczka();
    $w->odpowiedzSurowa = '{"error":"not_ready"}';
    $w->etykieta($zamowienie, (object) array_merge((array) $parametry, ['label_type' => $typ]));
    kolejka();
    wynik('etykieta, ustawienie „' . $typ . '”: PDF w formacie ' . $oczekiwany, ($w->wywolaniaApi[0]['adres'] ?? '') === '/v1/shipments/778001/label?format=Pdf&type=' . $oczekiwany, $w->wywolaniaApi[0]['adres'] ?? '');
}

wynik('błąd etykiety nie zmienia danych zamówienia', $stanZamowienia() === $przedEtykieta);

foreach (['bez przesyłki' => null, 'przy rezerwacji' => 'pending:' . time()] as $opis => $wartosc) {
    $ustawNumer($idShipx, $wartosc);
    $w = nowaWtyczka();
    $w->etykieta($zamowienie, $parametry);
    $k = kolejka();
    wynik('etykieta ' . $opis . ': InPost nie jest wołany, komunikat', $w->wywolaniaApi === [] && str_contains($k['tekst'], 'Brak ID przesyłki'), $k['tekst']);
}

$ustawNumer($idShipx, '778001');

// Wysłanie PDF kończy żądanie (exit), więc idzie w osobnym procesie.
$proces = static fn (string ...$argumenty): string => (string) shell_exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --proces ' . implode(' ', array_map('escapeshellarg', $argumenty)) . ' 2>&1'
);
$wyjscie = $proces('etykieta', (string) $idShipx);
wynik('PDF etykiety idzie do przeglądarki bez dodatkowych znaków', $wyjscie === "%PDF-1.4\natrapa etykiety\n%%EOF", var_export(substr($wyjscie, 0, 120), true));

// Nazwa pola zamówienia: dawna domyślna („Paczkomat InPost”) zmienia się na „Dostawa InPost”, nazwa administratora zostaje.
$nazwaPola  = static fn () => $pdo->query("SELECT field_realname FROM {$prefix}hikashop_field WHERE field_namekey = 'inpost_locker'")->fetchColumn();
$ustawNazwe = static fn (string $nazwa) => $pdo->prepare("UPDATE {$prefix}hikashop_field SET field_realname = :n WHERE field_namekey = 'inpost_locker'")->execute([':n' => $nazwa]);
foreach (['Paczkomat InPost' => Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_ORDER_FIELD_LABEL'), 'InPost Parcel Locker' => Text::_('PLG_HIKASHOPSHIPPING_INPOST_HIKA_ORDER_FIELD_LABEL'), 'Punkt odbioru' => 'Punkt odbioru'] as $stara => $oczekiwana) {
    $ustawNazwe($stara);
    $wyjscie = $proces('pole');
    wynik('pole zamówienia o nazwie „' . $stara . '”: po aktualizacji „' . $oczekiwana . '”', $wyjscie === 'POLE' && $nazwaPola() === $oczekiwana, $wyjscie . ' / ' . var_export($nazwaPola(), true));
}

// --- 13. Bezpieczeństwo -----------------------------------------------------

naglowek('13. Bezpieczeństwo: token formularza, kontekst, znaczniki HTML, SQL, dane dostępowe');

$ustawNumer($idShipx, null);
$wyjscie = $proces('akcja', 'create_shipment', (string) $idShipx, '0');
wynik('„Utwórz przesyłkę” bez tokenu formularza: przerwane, InPost nie jest wołany', !str_contains($wyjscie, 'AKCJA-WYKONANA') && str_contains($wyjscie, 'API:0') && $numerPrzesylki($idShipx) === null, trim($wyjscie));
$wyjscie = $proces('akcja', 'create_shipment', (string) $idShipx, '1');
wynik('kontrola: ta sama akcja z tokenem woła InPost', str_contains($wyjscie, 'AKCJA-WYKONANA') && str_contains($wyjscie, 'API:1'), trim($wyjscie));

$ustawNumer($idShipx, '778001');
$wyjscie = $proces('akcja', 'recreate_shipment', (string) $idShipx, '0');
wynik('„Utwórz ponownie” bez tokenu: przesyłka nie jest anulowana ani odpięta', !str_contains($wyjscie, 'AKCJA-WYKONANA') && str_contains($wyjscie, 'API:0') && (string) $numerPrzesylki($idShipx) === '778001', trim($wyjscie));

$we = $app->getInput();
$we->set('inpost_action', 'release_pending');
$we->post->set(Joomla\CMS\Session\Session::getFormToken(), '1');
$ustawNumer($idShipx, 'pending:' . time());

$we->set('order_id', $idShipx);
$w = nowaWtyczka();
$w->zaplecze          = false;
$w->parametryDostawy  = $parametry;
$html = $rysuj($w, $orderClass->get($idShipx), 'order_back_show');
wynik('poza zapleczem: akcja się nie wykonuje i nie ma panelu ShipX', str_starts_with((string) $numerPrzesylki($idShipx), 'pending:') && $w->przekierowania === [] && !str_contains($html, 'inpost_shipx_admin') && !str_contains($html, 'inpost_action'));

$we->set('order_id', $idShipx + 1000000);
$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$rysuj($w, $orderClass->get($idShipx), 'order_back_show');
wynik('akcja z numerem innego zamówienia nie dotyka tego zamówienia', str_starts_with((string) $numerPrzesylki($idShipx), 'pending:') && $w->przekierowania === []);

$we->set('order_id', $idShipx);
$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$rysuj($w, $orderClass->get($idShipx), 'order_back_show');
kolejka();
wynik('kontrola: z numerem tego zamówienia w zapleczu odblokowanie działa', $numerPrzesylki($idShipx) === null && $w->przekierowania === [$idShipx]);

$we->set('inpost_action', '');
$we->set('order_id', 0);

$ustawPunkt = static function (?string $punkt) use ($pdo, $prefix, $idShipx): void {
    $pdo->prepare("UPDATE {$prefix}hikashop_order SET inpost_locker = :p, inpost_tracking_number = NULL WHERE order_id = :id")->execute([':p' => $punkt, ':id' => $idShipx]);
};

$ustawPunkt('KRA010M - <script>alert(1)</script>"><img src=x onerror=alert(2)>');
$w = nowaWtyczka();
$w->parametryDostawy = $parametry;
$zXss  = $orderClass->get($idShipx);
$panel = $rysuj($w, $zXss, 'order_back_show');
$mail  = $rysuj($w, $zXss, 'email_notification_html');
$ustawPunkt($paczkomat);
wynik('punkt ze znacznikami HTML: panel i wiadomość pokazują go jako tekst', !str_contains($panel . $mail, '<script>alert') && !str_contains($panel . $mail, '<img src=x') && str_contains($panel, '&lt;script&gt;') && str_contains($mail, '&lt;script&gt;'));

$ustawNumer($idShipx, '778001');
$w = nowaWtyczka();
$w->parametryDostawy = (object) array_merge((array) $parametry, ['shipx_token' => $tokenSekret]);
$w->odpowiedzGet     = (object) ['status' => '<img src=x onerror=alert(3)>', 'tracking_number' => '<b>TRK</b>', '_httpCode' => 200];
$zamowienie = $orderClass->get($idShipx);
$panel = $rysuj($w, $zamowienie, 'order_back_show');
$mail  = $rysuj($w, $zamowienie, 'email_notification_html');
$ustawPunkt($paczkomat);
wynik('status i numer nadania z odpowiedzi InPost pokazane jako tekst', !str_contains($panel, '<img src=x') && !str_contains($panel, '<b>TRK</b>') && str_contains($panel, '&lt;b&gt;TRK&lt;/b&gt;'));
wynik('token ShipX nie pojawia się w panelu zamówienia ani w wiadomości', str_contains($panel, 'inpost_shipx_admin') && !str_contains($panel . $mail, $tokenSekret));

// Apostrof i fragment SQL w nazwie punktu: zapis przez HikaShopa i przez własne zapytanie wtyczki.
$zlosliwy = "KRA010M - O'Brien'); DROP TABLE {$prefix}inpost_nie_istnieje; --";
$app->setUserState('hikashop.inpost_locker', $zlosliwy);
[$idSql, $wierszSql] = $zapiszZamowienie($budujZamowienie());
kolejka();
wynik('punkt z apostrofem i SQL: zamówienie powstaje, wartość zapisana dosłownie', $idSql > 0 && $wierszSql['inpost_locker'] === $zlosliwy, var_export($wierszSql['inpost_locker'], true));

if ($idSql > 0) {
    $pdo->prepare("UPDATE {$prefix}hikashop_order SET inpost_locker = NULL, order_shipping_params = '' WHERE order_id = :id")->execute([':id' => $idSql]);
    $app->setUserState('hikashop.inpost_locker', $zlosliwy);
    $doPotwierdzenia = $orderClass->get($idSql);
    $metody          = [(object) ['shipping_id' => $idMetody, 'shipping_params' => (object) ['delivery_type' => 'locker']]];
    nowaWtyczka()->onAfterOrderConfirm($doPotwierdzenia, $metody, $idMetody);
    $zapisany = $pdo->query("SELECT inpost_locker FROM {$prefix}hikashop_order WHERE order_id = {$idSql}")->fetchColumn();
    wynik('zapis punktu przy potwierdzeniu: apostrof i SQL zapisane dosłownie', $zapisany === $zlosliwy, var_export($zapisany, true));
}

$app->setUserState('hikashop.inpost_locker', '');

// --- 14. Atrapa ShipX ---------------------------------------------------------

naglowek('14. Prawdziwe żądania HTTP do atrapy ShipX na 127.0.0.1 (nie do InPost)');

$logSerwera = $katalogLogow . '/atrapa.txt';
$atrapa     = proc_open(
    [PHP_BINARY, '-S', (string) parse_url(INPOST_ATRAPA_URL, PHP_URL_HOST) . ':' . parse_url(INPOST_ATRAPA_URL, PHP_URL_PORT), __DIR__ . '/atrapa-shipx.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $logSerwera, 'a'], 2 => ['file', $logSerwera, 'a']],
    $rury,
    null,
    array_merge(getenv(), ['INPOST_ATRAPA' => $katalogLogow])
);
register_shutdown_function(static function () use (&$atrapa): void {
    if (is_resource($atrapa)) {
        proc_terminate($atrapa);
    }
});

$gotowa = false;

for ($proba = 0; $proba < 50 && !$gotowa && is_resource($atrapa); $proba++) {
    $polaczenie = @fsockopen('127.0.0.1', (int) parse_url(INPOST_ATRAPA_URL, PHP_URL_PORT), $nrBledu, $opisBledu, 0.2);

    if ($polaczenie) {
        fclose($polaczenie);
        $gotowa = true;
    } else {
        usleep(100000);
    }
}

if (!$gotowa) {
    $pominiete++;
    echo '  POMINIĘTE cała sekcja: atrapa ShipX nie wystartowała na ' . INPOST_ATRAPA_URL . PHP_EOL;
} else {
    $odpowiedz = static function (int $kodHttp, string $tresc) use ($katalogLogow): void {
        file_put_contents($katalogLogow . '/odpowiedz.json', json_encode(['kod' => $kodHttp, 'tresc' => $tresc]));
        @unlink($katalogLogow . '/zadanie.json');
    };
    $zadanie        = static fn (): array => json_decode((string) @file_get_contents($katalogLogow . '/zadanie.json'), true) ?: [];
    $wSieci         = static function (): WtyczkaTestowa {
        $w       = nowaWtyczka();
        $w->siec = true;

        return $w;
    };
    $tokenAtrapy    = 'TOKEN-ATRAPA-' . $znacznik;
    $parametrySieci = (object) array_merge((array) $parametry, ['shipx_token' => $tokenAtrapy, 'shipx_organization_id' => '77']);

    $odpowiedz(201, '{"id":5550001,"status":"created","tracking_number":"TRKATR1"}');
    $daneApi = ['receiver' => ['first_name' => 'Zażółć', 'phone' => '600100200'], 'service' => 'inpost_locker_standard'];
    $r       = $wSieci()->api('POST', '/v1/organizations/77/shipments', $daneApi, $parametrySieci);
    $z       = $zadanie();
    wynik('POST w trybie sandbox: adres sandboxu z ID organizacji', ($z['metoda'] ?? '') === 'POST' && ($z['adres'] ?? '') === '/sandbox/v1/organizations/77/shipments', json_encode($z['adres'] ?? null));
    wynik('POST: token w nagłówku Authorization: Bearer', ($z['naglowki']['authorization'] ?? '') === 'Bearer ' . $tokenAtrapy);
    wynik('POST: nagłówki Content-Type i Accept JSON', ($z['naglowki']['content-type'] ?? '') === 'application/json' && ($z['naglowki']['accept'] ?? '') === 'application/json');
    wynik('POST: treść to JSON z danymi przesyłki, polskie znaki bez zmian', json_decode((string) ($z['tresc'] ?? ''), true) === $daneApi, (string) ($z['tresc'] ?? ''));
    wynik('HTTP 201: odpowiedź odczytana razem z kodem HTTP', is_object($r) && ($r->id ?? null) === 5550001 && ($r->_httpCode ?? null) === 201);

    $odpowiedz(200, '{"id":5550001,"status":"confirmed"}');
    $r = $wSieci()->api('GET', '/v1/shipments/5550001', null, (object) array_merge((array) $parametrySieci, ['api_mode' => 'production']));
    $z = $zadanie();
    wynik('GET w trybie produkcji: adres produkcji, bez treści', ($z['metoda'] ?? '') === 'GET' && ($z['adres'] ?? '') === '/prod/v1/shipments/5550001' && ($z['tresc'] ?? null) === '');
    wynik('HTTP 200: status przesyłki odczytany', is_object($r) && ($r->status ?? '') === 'confirmed' && ($r->_httpCode ?? 0) === 200);

    $odpowiedz(200, '{}');
    $wSieci()->api('GET', '/v1/shipments/1', null, (object) ['shipx_token' => $tokenAtrapy]);
    wynik('brak trybu API w ustawieniach: produkcja', str_starts_with((string) ($zadanie()['adres'] ?? ''), '/prod/'));

    $odpowiedz(200, '{"status":"cancelled"}');
    $wSieci()->api('DELETE', '/v1/shipments/5550001', null, $parametrySieci);
    $z = $zadanie();
    wynik('anulowanie: metoda DELETE na adres przesyłki', ($z['metoda'] ?? '') === 'DELETE' && ($z['adres'] ?? '') === '/sandbox/v1/shipments/5550001');

    $odpowiedz(200, "%PDF-1.4\nx");
    $pdf = $wSieci()->api('GET', '/v1/shipments/5550001/label?format=Pdf&type=A6', null, $parametrySieci, true);
    $z   = $zadanie();
    wynik('etykieta: Accept: application/pdf i format w adresie', ($z['naglowki']['accept'] ?? '') === 'application/pdf' && ($z['adres'] ?? '') === '/sandbox/v1/shipments/5550001/label?format=Pdf&type=A6');
    wynik('etykieta: PDF zwrócony bajt w bajt', $pdf === "%PDF-1.4\nx");

    foreach ([400 => 'validation_failed', 401 => 'unauthorized', 403 => 'forbidden', 404 => 'resource_not_found', 429 => 'too_many_requests', 500 => 'internal_server_error'] as $kodHttp => $blad) {
        $odpowiedz($kodHttp, (string) json_encode(['status' => $kodHttp, 'error' => $blad]));
        $w = $wSieci();
        $r = $w->api('POST', '/v1/organizations/77/shipments', ['x' => 1], $parametrySieci);
        wynik(
            'HTTP ' . $kodHttp . ': błąd odczytany, ' . ($kodHttp < 500 ? 'to odmowa' : 'to nie odmowa (przesyłka mogła powstać)'),
            is_object($r) && ($r->_httpCode ?? 0) === $kodHttp && ($r->error ?? '') === $blad && $w->odmowa($r) === ($kodHttp < 500)
        );
    }

    foreach (['502 ze stroną HTML' => [502, '<html>Bad Gateway</html>'], '200 pusta' => [200, ''], '200 z tablicą zamiast obiektu' => [200, '[1,2]'], '200 z uciętym JSON' => [200, '{"id":55']] as $opis => [$kodHttp, $tresc]) {
        $odpowiedz($kodHttp, $tresc);
        $w = $wSieci();
        $r = $w->api('POST', '/v1/organizations/77/shipments', ['x' => 1], $parametrySieci);
        wynik('odpowiedź ' . $opis . ': surowa treść z kodem HTTP, nie odmowa', is_object($r) && ($r->_httpCode ?? 0) === $kodHttp && ($r->_raw ?? null) === $tresc && !isset($r->id) && $w->odmowa($r) === false);
    }

    // Tworzenie przesyłki od przycisku do bazy, z prawdziwym żądaniem HTTP i włączonym dziennikiem.
    $ustawNumer($idShipx, null);
    $pdo->exec("UPDATE {$prefix}hikashop_order SET inpost_tracking_number = NULL WHERE order_id = {$idShipx}");
    $zamowienie      = $orderClass->get($idShipx);
    $dziennikSieci   = $katalogLogow . '/siec_debug.php';
    $parametryDebug  = (object) array_merge((array) $parametrySieci, ['debug' => 1]);
    $utworzWSieci    = static function (int $kodHttp, string $tresc) use ($odpowiedz, $wSieci, $zamowienie, $kod, $parametryDebug, $dziennikSieci): array {
        $odpowiedz($kodHttp, $tresc);
        $w                = $wSieci();
        $w->plikDziennika = $dziennikSieci;
        $w->utworz($zamowienie, $kod, $parametryDebug);

        return [$w, kolejka()];
    };

    [, $k] = $utworzWSieci(500, '{"error":"internal_server_error"}');
    wynik('tworzenie, HTTP 500: rezerwacja zostaje, błąd o nieznanym wyniku', str_starts_with((string) $numerPrzesylki($idShipx), 'pending:') && $k['typy'] === ['error'] && str_contains($k['tekst'], '#' . $idShipx), $k['tekst']);
    $ustawNumer($idShipx, null);

    [, $k] = $utworzWSieci(200, '');
    wynik('tworzenie, HTTP 200 bez treści: rezerwacja zostaje', str_starts_with((string) $numerPrzesylki($idShipx), 'pending:'), $k['tekst']);
    $ustawNumer($idShipx, null);

    foreach ([401 => ['unauthorized', 'Token API jest nieprawidłowy'], 403 => ['forbidden', 'Organization ID'], 429 => ['too_many_requests', 'too_many_requests']] as $kodHttp => [$blad, $fragment]) {
        [, $k] = $utworzWSieci($kodHttp, (string) json_encode(['status' => $kodHttp, 'error' => $blad]));
        wynik('tworzenie, HTTP ' . $kodHttp . ': rezerwacja zwolniona, czytelny błąd', $numerPrzesylki($idShipx) === null && $k['typy'] === ['error'] && str_contains($k['tekst'], $fragment), $k['tekst']);
    }

    // Odpowiedź z danymi odbiorcy, jak prawdziwa z ShipX: nie mogą trafić do dziennika.
    [$w, $k] = $utworzWSieci(201, (string) json_encode(['id' => 5550002, 'status' => 'created', 'tracking_number' => 'TRKATR2', 'receiver' => ['first_name' => 'Jan', 'last_name' => 'Testowy', 'email' => $email, 'phone' => '600100200', 'address' => ['line1' => 'Testowa 1']]]));
    wynik('tworzenie, HTTP 201: numer przesyłki i numer nadania w zamówieniu', (string) $numerPrzesylki($idShipx) === '5550002' && $numerNadania($idShipx) === 'TRKATR2' && $w->przekierowania === [$idShipx]);

    $odpowiedz(201, '{"id":5550003}');
    $w = $wSieci();
    $w->utworz($zamowienie, $kod, $parametrySieci);
    kolejka();
    wynik('drugie kliknięcie: żadne żądanie nie wychodzi, przesyłka bez zmian', $zadanie() === [] && (string) $numerPrzesylki($idShipx) === '5550002');

    $dziennik = (string) @file_get_contents($dziennikSieci);
    wynik('dziennik: wywołania API z kodami HTTP i odmowy', str_contains($dziennik, 'ShipX API Call') && str_contains($dziennik, '"http_code": 401') && str_contains($dziennik, 'Shipment creation failed'));
    wynik('dziennik: bez tokenu API i nagłówka Authorization', $dziennik !== '' && !str_contains($dziennik, $tokenAtrapy) && stripos($dziennik, 'Bearer') === false);
    $daneOsobowe = array_filter(['Testowy', '600100200', 'Testowa 1', $email], static fn ($d) => str_contains($dziennik, $d));
    wynik('dziennik: bez danych odbiorcy (nazwisko, telefon, adres, e-mail) w żądaniu i odpowiedzi', $dziennik !== '' && $daneOsobowe === [], implode(', ', $daneOsobowe));
    wynik('dziennik: numer zamówienia, numer przesyłki i numer nadania zostają', str_contains($dziennik, '"order_id": ' . $idShipx) && str_contains($dziennik, '"id": 5550002') && str_contains($dziennik, 'TRKATR2'));

    // Brak połączenia: serwer zatrzymany, port zamknięty.
    proc_terminate($atrapa);
    proc_close($atrapa);
    $atrapa = null;

    wynik('brak połączenia z ShipX: null, bez wyjątku', $wSieci()->api('GET', '/v1/shipments/1', null, $parametrySieci) === null);

    $ustawNumer($idShipx, null);
    $w = $wSieci();
    $w->utworz($zamowienie, $kod, $parametrySieci);
    $k = kolejka();
    wynik('brak połączenia przy tworzeniu: rezerwacja zostaje, błąd o nieznanym wyniku', str_starts_with((string) $numerPrzesylki($idShipx), 'pending:') && str_contains($k['tekst'], '#' . $idShipx), $k['tekst']);
    $ustawNumer($idShipx, null);
}

// --- 15. Dane InPost po zmianie statusu ----------------------------------------

naglowek('15. Dane InPost w zamówieniu po zmianie statusu przez HikaShopa');

$daneInpost = static fn (int $id): array => $pdo->query("SELECT order_status, inpost_locker, inpost_shipment_id, inpost_tracking_number, order_shipping_params FROM {$prefix}hikashop_order WHERE order_id = {$id}")->fetch(PDO::FETCH_ASSOC);
// Tak zmienia status zaplecze HikaShopa: obiekt z samym numerem i statusem; bez powiadomienia klienta.
$zmienStatus = static function (int $id, string $status) use ($orderClass): int {
    $z          = new stdClass();
    $z->order_id     = $id;
    $z->order_status = $status;
    $z->history      = (object) ['history_notified' => 0];

    return (int) $orderClass->save($z);
};

$pdo->prepare("UPDATE {$prefix}hikashop_order SET inpost_locker = :p, inpost_shipment_id = '779001', inpost_tracking_number = 'TRKSTATUS' WHERE order_id = :id")->execute([':p' => $paczkomat, ':id' => $idShipx]);

foreach ([$idShipx => ['shipped', 'confirmed'], $idNowego => ['confirmed', 'cancelled']] as $id => $statusy) {
    $przed = $daneInpost($id);

    foreach ($statusy as $status) {
        $zapisano = $zmienStatus($id, $status);
        $po       = $daneInpost($id);
        unset($po['order_status']);
        $oczekiwane = $przed;
        unset($oczekiwane['order_status']);
        wynik(
            'zamówienie ' . ($id === $idShipx ? 'z przesyłką' : 'z kasy') . ', status „' . $status . '”: punkt, przesyłka, numer nadania i parametry dostawy bez zmian',
            $zapisano === $id && $daneInpost($id)['order_status'] === $status && $po === $oczekiwane,
            json_encode(array_diff_assoc((array) $po, (array) $oczekiwane), JSON_UNESCAPED_UNICODE)
        );
    }
}

wynik('kontrola: zamówienie z kasy ma punkt w parametrach dostawy', str_contains((string) $daneInpost($idNowego)['order_shipping_params'], $kod));
kolejka();

// --- podsumowanie ---------------------------------------------------------

echo PHP_EOL . 'Zdane: ' . $zdane . ', błędy: ' . $bledy . ', pominięte: ' . $pominiete . PHP_EOL;

exit($bledy === 0 ? 0 : 1);
