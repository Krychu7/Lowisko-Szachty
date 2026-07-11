<?php
/**
 * ============================================
 * ŁOWISKO SZACHTY — Plik konfiguracyjny
 * ============================================
 * WAŻNE: To jedyny plik, który musisz edytować, żeby podłączyć
 * prawdziwą bazę danych i prawdziwe (produkcyjne) konto Przelewy24.
 *
 * Plik jest obecnie ustawiony w TRYBIE TESTOWYM (sandbox).
 * Gdy będziesz gotowy do działania na żywo:
 *   1. Uzupełnij dane bazy danych poniżej (otrzymasz je od swojego hostingu).
 *   2. Zarejestruj się na https://www.przelewy24.pl/ i poczekaj na aktywację konta.
 *   3. Zamień P24_MERCHANT_ID, P24_POS_ID, P24_CRC, P24_API_KEY na dane produkcyjne.
 *   4. Zmień P24_SANDBOX na false.
 * ============================================
 */

// ---------- BAZA DANYCH ----------
// Te dane otrzymasz od swojego hostingu (np. w panelu klienta / cPanel).
define('DB_HOST', 'localhost');
define('DB_NAME', 'lowisko_szachty');
define('DB_USER', 'TWOJA_NAZWA_UZYTKOWNIKA_DB');   // <-- uzupełnij
define('DB_PASS', 'TWOJE_HASLO_DB');                // <-- uzupełnij

// ---------- PRZELEWY24 ----------
// Tryb testowy (sandbox) - dane testowe, NIE prawdziwe pieniądze.
// Aby przejść na prawdziwe płatności, zarejestruj się na przelewy24.pl,
// poczekaj na weryfikację konta i wklej tutaj swoje dane produkcyjne.
define('P24_SANDBOX', true);  // <-- zmień na false gdy będziesz gotowy do działania na żywo

define('P24_MERCHANT_ID', '12345');        // <-- zastąp swoim Merchant ID z panelu P24
define('P24_POS_ID', '12345');             // <-- zwykle taki sam jak Merchant ID
define('P24_CRC', 'twoj-klucz-crc');       // <-- klucz CRC z panelu P24 (Ustawienia -> Klucze)
define('P24_API_KEY', 'twoj-klucz-api');   // <-- klucz API z panelu P24 (Ustawienia -> Klucze)

define('P24_API_URL', P24_SANDBOX
  ? 'https://sandbox.przelewy24.pl'
  : 'https://secure.przelewy24.pl');

// ---------- USTAWIENIA STRONY ----------
// Pełny adres Twojej strony (bez ukośnika na końcu).
// Potrzebny do budowania linków powrotnych po płatności.
define('SITE_URL', 'https://www.lowisko-szachty.pl');  // <-- uzupełnij swoim prawdziwym adresem

// Adres e-mail, na który mają przychodzić powiadomienia o nowych rezerwacjach.
define('ADMIN_EMAIL', 'kontakt@lowisko-szachty.pl');  // <-- uzupełnij

// Czas (w minutach) na opłacenie rezerwacji, zanim termin zostanie zwolniony.
define('REZERWACJA_TIMEOUT_MIN', 15);

// ---------- STAWKI PRZEDPŁATY (zł / osobę) ----------
// Zgodnie z cennikiem łowiska — przedpłata liczona jest per osoba wędkująca.
// UWAGA: Rezerwacja online dostępna jest TYLKO od zezwolenia dobowego (min. 2 doby).
// Zezwolenia dzienne (1 doba) sprzedawane są wyłącznie telefonicznie, dlatego
// nie ma tu stawki "dziennej".
define('STAWKA_PRZEDPLATY', [
  'do_2_dob'   => 50,   // rezerwacja do 2 dób
  'do_4_dob'   => 100,  // rezerwacja do 4 dób
  'powyzej_4'  => 200,  // rezerwacja powyżej 4 dób
]);

// ---------- POŁĄCZENIE Z BAZĄ ----------
function getPDO() {
  static $pdo = null;
  if ($pdo === null) {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    try {
      $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      ]);
    } catch (PDOException $e) {
      http_response_code(500);
      die(json_encode(['error' => 'Błąd połączenia z bazą danych. Sprawdź dane w config/config.php.']));
    }
  }
  return $pdo;
}
