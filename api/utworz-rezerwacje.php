<?php
/**
 * ============================================
 * API: utworz-rezerwacje.php
 * ============================================
 * Przyjmuje dane formularza rezerwacji (POST, JSON), tworzy rezerwację
 * ze statusem 'oczekujaca' (blokuje termin na 15 minut), inicjuje transakcję
 * w Przelewy24 i zwraca frontendowi link do strony płatności.
 *
 * Oczekiwane dane wejściowe (JSON):
 * {
 *   "stanowisko_id": 4,
 *   "data_od": "2026-07-05",
 *   "data_do": "2026-07-06",
 *   "imie_nazwisko": "Paweł Kowalski",
 *   "telefon": "600123456",
 *   "email": "pawel@example.com",
 *   "liczba_osob": 2,
 *   "pozycje_cennika": [{"usluga": "Wędkowanie dobowe - 3 wędki gruntowe", "cena": 125}]
 * }
 *
 * Odpowiedź sukcesu:
 * { "ok": true, "token": "...", "platnosc_url": "https://sandbox.przelewy24.pl/trnRequest/..." }
 * ============================================
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/helpers.php';

$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => 'Nieprawidłowe dane formularza.']);
  exit;
}

// ---------- Walidacja danych wejściowych ----------
$stanowiskoId   = isset($input['stanowisko_id']) ? (int)$input['stanowisko_id'] : 0;
$dataOd         = $input['data_od'] ?? '';
$dataDo         = $input['data_do'] ?? '';
$imieNazwisko   = trim($input['imie_nazwisko'] ?? '');
$telefon        = trim($input['telefon'] ?? '');
$email          = trim($input['email'] ?? '');
$liczbaOsob     = isset($input['liczba_osob']) ? (int)$input['liczba_osob'] : 1;
$pozycjeCennika = $input['pozycje_cennika'] ?? [];

$bledy = [];

if ($stanowiskoId < 1 || $stanowiskoId > 20) $bledy[] = 'Nieprawidłowy numer stanowiska.';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataOd)) $bledy[] = 'Nieprawidłowa data początkowa.';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataDo)) $bledy[] = 'Nieprawidłowa data końcowa.';
if ($dataOd && $dataDo && $dataOd > $dataDo) $bledy[] = 'Data początkowa musi być wcześniejsza niż data końcowa (lub taka sama).';
if (strlen($imieNazwisko) < 3) $bledy[] = 'Podaj imię i nazwisko.';
if (!preg_match('/^[\d\s+\-]{6,20}$/', $telefon)) $bledy[] = 'Podaj prawidłowy numer telefonu.';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $bledy[] = 'Podaj prawidłowy adres e-mail.';
if ($liczbaOsob < 1 || $liczbaOsob > 4) $bledy[] = 'Liczba osób musi być pomiędzy 1 a 4 (maksymalnie zgodnie z regulaminem stanowiska).';

// Nie pozwól rezerwować dat z przeszłości
if ($dataOd && $dataOd < date('Y-m-d')) $bledy[] = 'Nie można rezerwować dat z przeszłości.';

// Rezerwacja online dostępna jest tylko od zezwolenia dobowego (min. 2 doby).
// Zezwolenia dzienne (1 doba) sprzedawane są wyłącznie telefonicznie - sprawdzamy to
// też po stronie serwera, na wypadek gdyby ktoś próbował obejść walidację frontendową.
if ($dataOd && $dataDo && $dataOd <= $dataDo && !spelniaMinimalnyOkresOnline($dataOd, $dataDo)) {
  $bledy[] = 'Rezerwacja online dostępna jest od 2 dób. Zezwolenie dzienne (1 doba) można wykupić tylko telefonicznie: 507 503 100.';
}

if (!empty($bledy)) {
  http_response_code(422);
  echo json_encode(['ok' => false, 'error' => implode(' ', $bledy)]);
  exit;
}

try {
  $pdo = getPDO();

  // ---------- Sprawdź, czy termin jest wciąż wolny ----------
  if (!terminJestWolny($pdo, $stanowiskoId, $dataOd, $dataDo)) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'Wybrany termin został już zarezerwowany przez kogoś innego. Wybierz inny zakres dat.']);
    exit;
  }

  // ---------- Policz przedpłatę i kwotę całkowitą (informacyjną) ----------
  $kwotaPrzedplaty = obliczPrzedplate($dataOd, $dataDo, $liczbaOsob);
  $kwotaCalkowita = 0;
  foreach ($pozycjeCennika as $pozycja) {
    $kwotaCalkowita += (float)($pozycja['cena'] ?? 0);
  }

  $token = generujToken();
  $wygasaO = (new DateTime())->modify('+' . REZERWACJA_TIMEOUT_MIN . ' minutes')->format('Y-m-d H:i:s');

  // ---------- Zapisz rezerwację jako "oczekująca" ----------
  $stmt = $pdo->prepare("
    INSERT INTO rezerwacje
      (stanowisko_id, data_od, data_do, imie_nazwisko, telefon, email, liczba_osob,
       pozycje_cennika, kwota_calkowita, kwota_przedplaty, status, token, wygasa_o)
    VALUES
      (:sid, :data_od, :data_do, :imie, :tel, :email, :osoby,
       :pozycje, :kwota_calk, :kwota_przed, 'oczekujaca', :token, :wygasa)
  ");
  $stmt->execute([
    'sid' => $stanowiskoId,
    'data_od' => $dataOd,
    'data_do' => $dataDo,
    'imie' => $imieNazwisko,
    'tel' => $telefon,
    'email' => $email,
    'osoby' => $liczbaOsob,
    'pozycje' => json_encode($pozycjeCennika, JSON_UNESCAPED_UNICODE),
    'kwota_calk' => $kwotaCalkowita,
    'kwota_przed' => $kwotaPrzedplaty,
    'token' => $token,
    'wygasa' => $wygasaO,
  ]);
  $rezerwacjaId = (int)$pdo->lastInsertId();

  // ---------- Zainicjuj transakcję w Przelewy24 ----------
  $sessionId = 'rez_' . $rezerwacjaId . '_' . substr($token, 0, 12);

  $p24Data = [
    'merchantId' => (int)P24_MERCHANT_ID,
    'posId' => (int)P24_POS_ID,
    'sessionId' => $sessionId,
    'amount' => (int)round($kwotaPrzedplaty * 100), // P24 wymaga kwoty w groszach
    'currency' => 'PLN',
    'description' => "Rezerwacja stanowiska nr {$stanowiskoId}, {$dataOd} - {$dataDo}",
    'email' => $email,
    'client' => $imieNazwisko,
    'country' => 'PL',
    'language' => 'pl',
    'urlReturn' => SITE_URL . '/stanowiska/rezerwacja-status.html?token=' . $token,
    'urlStatus' => SITE_URL . '/api/webhook-platnosc.php',
  ];
  $p24Data['sign'] = hash('sha384', json_encode([
    'sessionId' => $p24Data['sessionId'],
    'merchantId' => $p24Data['merchantId'],
    'amount' => $p24Data['amount'],
    'currency' => $p24Data['currency'],
    'crc' => P24_CRC,
  ]));

  $ch = curl_init(P24_API_URL . '/api/v1/transaction/register');
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
      'Content-Type: application/json',
      'Authorization: Basic ' . base64_encode(P24_POS_ID . ':' . P24_API_KEY),
    ],
    CURLOPT_POSTFIELDS => json_encode($p24Data, JSON_UNESCAPED_UNICODE),
    CURLOPT_TIMEOUT => 15,
  ]);
  $response = curl_exec($ch);
  $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  $p24Result = json_decode($response, true);

  if ($httpCode !== 200 || empty($p24Result['data']['token'])) {
    // Płatność się nie powiodła - usuń rezerwację, żeby nie blokowała terminu na próżno
    $pdo->prepare("DELETE FROM rezerwacje WHERE id = :id")->execute(['id' => $rezerwacjaId]);
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'Nie udało się zainicjować płatności. Spróbuj ponownie za chwilę lub zadzwoń: 507 503 100.']);
    exit;
  }

  $p24Token = $p24Result['data']['token'];

  // Zapisz log płatności
  $pdo->prepare("
    INSERT INTO platnosci (rezerwacja_id, p24_session_id, kwota, status)
    VALUES (:rid, :sid, :kwota, 'utworzona')
  ")->execute([
    'rid' => $rezerwacjaId,
    'sid' => $sessionId,
    'kwota' => $kwotaPrzedplaty,
  ]);

  echo json_encode([
    'ok' => true,
    'token' => $token,
    'kwota_przedplaty' => $kwotaPrzedplaty,
    'platnosc_url' => P24_API_URL . '/trnRequest/' . $p24Token,
    'wygasa_o' => $wygasaO,
  ]);

} catch (Exception $e) {
  http_response_code(500);
  echo json_encode(['ok' => false, 'error' => 'Błąd serwera. Spróbuj ponownie lub zadzwoń: 507 503 100.']);
}
