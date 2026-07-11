<?php
/**
 * ============================================
 * API: dostepnosc.php
 * ============================================
 * Zwraca listę dat zarezerwowanych (blokujących) dla danego stanowiska.
 * Wywołanie: GET /api/dostepnosc.php?stanowisko=4
 *
 * Odpowiedź JSON:
 * { "stanowisko": 4, "zarezerwowane": ["2026-07-05", "2026-07-06", ...] }
 *
 * Każda data w tablicy "zarezerwowane" to JEDEN dzień, który frontend
 * pokoloruje na czerwono w kalendarzu.
 * ============================================
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/config.php';

$stanowiskoId = isset($_GET['stanowisko']) ? (int)$_GET['stanowisko'] : 0;

if ($stanowiskoId < 1 || $stanowiskoId > 20) {
  http_response_code(400);
  echo json_encode(['error' => 'Nieprawidłowy numer stanowiska. Podaj wartość od 1 do 20.']);
  exit;
}

try {
  $pdo = getPDO();

  // Najpierw oznacz przeterminowane "oczekujące" rezerwacje jako wygasłe,
  // żeby nie blokowały terminu na zawsze jeśli ktoś nie dokończył płatności.
  $pdo->exec("
    UPDATE rezerwacje
    SET status = 'wygasla'
    WHERE status = 'oczekujaca' AND wygasa_o <= NOW()
  ");

  // Pobierz wszystkie rezerwacje, które wciąż blokują termin (potwierdzone + oczekujące w trakcie 15-min okna)
  $stmt = $pdo->prepare("
    SELECT data_od, data_do
    FROM v_blokujace_rezerwacje
    WHERE stanowisko_id = :sid
  ");
  $stmt->execute(['sid' => $stanowiskoId]);
  $rows = $stmt->fetchAll();

  $zarezerwowane = [];
  foreach ($rows as $row) {
    $start = new DateTime($row['data_od']);
    $end = new DateTime($row['data_do']);
    $end->modify('+1 day'); // żeby pętla objęła dzień data_do włącznie

    while ($start < $end) {
      $zarezerwowane[] = $start->format('Y-m-d');
      $start->modify('+1 day');
    }
  }

  $zarezerwowane = array_values(array_unique($zarezerwowane));

  echo json_encode([
    'stanowisko' => $stanowiskoId,
    'zarezerwowane' => $zarezerwowane,
  ]);

} catch (Exception $e) {
  http_response_code(500);
  echo json_encode(['error' => 'Błąd serwera podczas sprawdzania dostępności.']);
}
