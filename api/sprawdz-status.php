<?php
/**
 * ============================================
 * API: sprawdz-status.php
 * ============================================
 * Wywoływane przez stronę powrotną po płatności (rezerwacja-status.html),
 * żeby sprawdzić, czy webhook P24 już zdążył potwierdzić rezerwację.
 *
 * Wywołanie: GET /api/sprawdz-status.php?token=...
 * ============================================
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/config.php';

$token = $_GET['token'] ?? '';

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
  http_response_code(400);
  echo json_encode(['error' => 'Nieprawidłowy token.']);
  exit;
}

try {
  $pdo = getPDO();

  $stmt = $pdo->prepare("
    SELECT stanowisko_id, data_od, data_do, imie_nazwisko, kwota_przedplaty, status, wygasa_o
    FROM rezerwacje
    WHERE token = :token
    LIMIT 1
  ");
  $stmt->execute(['token' => $token]);
  $rez = $stmt->fetch();

  if (!$rez) {
    http_response_code(404);
    echo json_encode(['error' => 'Nie znaleziono rezerwacji.']);
    exit;
  }

  echo json_encode([
    'status' => $rez['status'],
    'stanowisko_id' => $rez['stanowisko_id'],
    'data_od' => $rez['data_od'],
    'data_do' => $rez['data_do'],
    'imie_nazwisko' => $rez['imie_nazwisko'],
    'kwota_przedplaty' => $rez['kwota_przedplaty'],
  ]);

} catch (Exception $e) {
  http_response_code(500);
  echo json_encode(['error' => 'Błąd serwera.']);
}
