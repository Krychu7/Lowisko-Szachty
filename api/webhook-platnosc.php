<?php
/**
 * ============================================
 * API: webhook-platnosc.php
 * ============================================
 * Ten plik NIE jest wywoływany przez użytkownika - wywołuje go automatycznie
 * serwer Przelewy24, gdy status płatności się zmieni (np. klient zapłacił).
 *
 * Adres tego pliku (urlStatus) jest przekazywany do P24 przy tworzeniu transakcji
 * w utworz-rezerwacje.php — musi być publicznie dostępny pod prawdziwym adresem
 * Twojej strony (zob. SITE_URL w config.php).
 *
 * Logika:
 *  1. P24 wysyła POST z danymi transakcji.
 *  2. Sprawdzamy podpis (sign) żeby upewnić się, że żądanie naprawdę pochodzi z P24.
 *  3. Wywołujemy "transaction/verify" w API P24, by ostatecznie potwierdzić płatność.
 *  4. Jeśli potwierdzona — oznaczamy rezerwację jako 'potwierdzona' (termin trwale czerwony).
 * ============================================
 */

require_once __DIR__ . '/../config/config.php';

http_response_code(200); // P24 wymaga zawsze 200 OK, nawet jeśli coś pójdzie nie tak po naszej stronie

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!$data || empty($data['sessionId'])) {
  error_log('[P24 webhook] Brak danych lub sessionId w żądaniu: ' . $raw);
  exit;
}

try {
  $pdo = getPDO();

  // Znajdź odpowiadający wpis płatności
  $stmt = $pdo->prepare("SELECT * FROM platnosci WHERE p24_session_id = :sid LIMIT 1");
  $stmt->execute(['sid' => $data['sessionId']]);
  $platnosc = $stmt->fetch();

  if (!$platnosc) {
    error_log('[P24 webhook] Nie znaleziono płatności dla sessionId: ' . $data['sessionId']);
    exit;
  }

  // ---------- Zweryfikuj podpis nadesłany przez P24 ----------
  $expectedSign = hash('sha384', json_encode([
    'merchantId' => $data['merchantId'] ?? null,
    'posId' => $data['posId'] ?? null,
    'sessionId' => $data['sessionId'],
    'amount' => $data['amount'] ?? null,
    'currency' => $data['currency'] ?? null,
    'orderId' => $data['orderId'] ?? null,
    'methodId' => $data['methodId'] ?? null,
    'statement' => $data['statement'] ?? null,
    'crc' => P24_CRC,
  ]));

  if (!isset($data['sign']) || !hash_equals($expectedSign, $data['sign'])) {
    error_log('[P24 webhook] Nieprawidłowy podpis dla sessionId: ' . $data['sessionId']);
    $pdo->prepare("UPDATE platnosci SET status='blad', surowa_odpowiedz=:r, zaktualizowano=NOW() WHERE id=:id")
        ->execute(['r' => $raw, 'id' => $platnosc['id']]);
    exit;
  }

  // ---------- Potwierdź transakcję wywołując API P24 (transaction/verify) ----------
  $verifyData = [
    'merchantId' => (int)P24_MERCHANT_ID,
    'posId' => (int)P24_POS_ID,
    'sessionId' => $data['sessionId'],
    'amount' => $data['amount'],
    'currency' => $data['currency'] ?? 'PLN',
    'orderId' => $data['orderId'],
  ];
  $verifyData['sign'] = hash('sha384', json_encode([
    'sessionId' => $verifyData['sessionId'],
    'orderId' => $verifyData['orderId'],
    'amount' => $verifyData['amount'],
    'currency' => $verifyData['currency'],
    'crc' => P24_CRC,
  ]));

  $ch = curl_init(P24_API_URL . '/api/v1/transaction/verify');
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
      'Content-Type: application/json',
      'Authorization: Basic ' . base64_encode(P24_POS_ID . ':' . P24_API_KEY),
    ],
    CURLOPT_POSTFIELDS => json_encode($verifyData, JSON_UNESCAPED_UNICODE),
    CURLOPT_TIMEOUT => 15,
  ]);
  $verifyResponse = curl_exec($ch);
  $verifyHttpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  $verifyResult = json_decode($verifyResponse, true);
  $sukces = ($verifyHttpCode === 200 && isset($verifyResult['data']['status']) && $verifyResult['data']['status'] === 'success');

  if ($sukces) {
    // ---------- Płatność potwierdzona: oznacz rezerwację jako potwierdzoną ----------
    $pdo->beginTransaction();

    $pdo->prepare("
      UPDATE platnosci
      SET status='zweryfikowana', p24_order_id=:order_id, surowa_odpowiedz=:r, zaktualizowano=NOW()
      WHERE id=:id
    ")->execute([
      'order_id' => $data['orderId'],
      'r' => $raw,
      'id' => $platnosc['id'],
    ]);

    $pdo->prepare("
      UPDATE rezerwacje
      SET status='potwierdzona', potwierdzono_o=NOW()
      WHERE id=:id
    ")->execute(['id' => $platnosc['rezerwacja_id']]);

    $pdo->commit();

    // Powiadomienie e-mail do opiekuna łowiska (best effort - błąd wysyłki nie przerywa procesu)
    $stmt = $pdo->prepare("SELECT * FROM rezerwacje WHERE id = :id");
    $stmt->execute(['id' => $platnosc['rezerwacja_id']]);
    $rez = $stmt->fetch();
    if ($rez) {
      $temat = "Nowa potwierdzona rezerwacja - stanowisko {$rez['stanowisko_id']}";
      $wiadomosc = "Stanowisko: {$rez['stanowisko_id']}\n"
                 . "Termin: {$rez['data_od']} - {$rez['data_do']}\n"
                 . "Wędkarz: {$rez['imie_nazwisko']}\n"
                 . "Telefon: {$rez['telefon']}\n"
                 . "Email: {$rez['email']}\n"
                 . "Liczba osób: {$rez['liczba_osob']}\n"
                 . "Przedpłata: {$rez['kwota_przedplaty']} zł (opłacona)\n";
      @mail(ADMIN_EMAIL, $temat, $wiadomosc);
    }

  } else {
    $pdo->prepare("
      UPDATE platnosci SET status='blad', surowa_odpowiedz=:r, zaktualizowano=NOW() WHERE id=:id
    ")->execute(['r' => $raw, 'id' => $platnosc['id']]);
    error_log('[P24 webhook] Weryfikacja nie powiodła się dla sessionId: ' . $data['sessionId']);
  }

} catch (Exception $e) {
  error_log('[P24 webhook] Wyjątek: ' . $e->getMessage());
}
