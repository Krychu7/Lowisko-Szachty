# Łowisko Szachty — Instrukcja wdrożenia systemu rezerwacji online

System pozwala wędkarzom samodzielnie wybrać zakres dat na wybranym stanowisku,
podać swoje dane, zapłacić przedpłatę online (Przelewy24) i automatycznie
zablokować termin w kalendarzu (czerwony = zarezerwowane).

## Czego potrzebujesz

1. Hostingu z PHP 7.4+ oraz bazą MySQL (masz to już — hosting współdzielony z PHP + MySQL).
2. Konta w Przelewy24 (na start: konto **sandbox/testowe**, później produkcyjne).

---

## Krok 1 — Baza danych

1. Zaloguj się do panelu swojego hostingu (np. cPanel / DirectAdmin) i wejdź w **phpMyAdmin**.
2. Utwórz nową bazę danych (jeśli Twój hosting wymaga ręcznego tworzenia bazy przed importem).
3. Zaimportuj plik `sql/schema.sql` — to utworzy wszystkie potrzebne tabele
   (`stanowiska`, `rezerwacje`, `platnosci`) oraz wstępnie wypełni 20 stanowisk.
4. Zapisz sobie: **nazwę bazy danych**, **nazwę użytkownika MySQL** i **hasło** —
   większość hostingów tworzy je automatycznie przy zakładaniu bazy.

## Krok 2 — Konfiguracja (`config/config.php`)

Otwórz plik `config/config.php` i uzupełnij:

```php
define('DB_HOST', 'localhost');           // zwykle 'localhost', sprawdź w panelu hostingu
define('DB_NAME', 'lowisko_szachty');     // nazwa bazy, którą utworzyłeś
define('DB_USER', 'TWOJA_NAZWA...');      // użytkownik MySQL
define('DB_PASS', 'TWOJE_HASLO...');      // hasło MySQL
```

oraz adres strony i e-mail powiadomień:

```php
define('SITE_URL', 'https://www.lowisko-szachty.pl');  // Twój prawdziwy adres domeny
define('ADMIN_EMAIL', 'kontakt@lowisko-szachty.pl');
```

## Krok 3 — Konto Przelewy24 (tryb testowy / sandbox)

1. Wejdź na **https://www.przelewy24.pl/** i zarejestruj się jako sprzedawca.
2. Poproś o (lub automatycznie otrzymasz) dostęp do **panelu sandbox**:
   https://sandbox.przelewy24.pl/
3. W panelu sandbox znajdziesz w zakładce „Twój profil” / „Ustawienia”:
   - **Merchant ID**
   - **POS ID** (zwykle identyczny z Merchant ID)
   - **Klucz CRC**
   - **Klucz API** (do autoryzacji żądań REST)
4. Wklej te dane w `config/config.php`:

```php
define('P24_SANDBOX', true);   // tryb testowy - zostaw "true" na razie
define('P24_MERCHANT_ID', 'TU_WKLEJ');
define('P24_POS_ID', 'TU_WKLEJ');
define('P24_CRC', 'TU_WKLEJ');
define('P24_API_KEY', 'TU_WKLEJ');
```

5. W panelu sandbox Przelewy24 ustaw **adres powiadomień (urlStatus)** na:
   `https://www.twoja-domena.pl/api/webhook-platnosc.php`
   (to jest też ustawiane automatycznie przy każdej transakcji przez nasz kod,
   ale część kont wymaga też globalnej konfiguracji w panelu).

### Testowanie płatności w sandboxie

W trybie sandbox **nie płacisz prawdziwymi pieniędzmi** — Przelewy24 udostępnia
specjalne "testowe metody płatności", które symulują sukces lub porażkę
transakcji. Znajdziesz je na stronie płatności w trakcie testowej rezerwacji.

## Krok 4 — Przejście na płatności prawdziwe (produkcja)

Gdy wszystko przetestujesz i będziesz gotowy na prawdziwe rezerwacje:

1. Zarejestruj **prawdziwe** (nie sandbox) konto na przelewy24.pl i poczekaj na
   weryfikację firmy (to może potrwać kilka dni).
2. W `config/config.php` zmień:

```php
define('P24_SANDBOX', false);
define('P24_MERCHANT_ID', 'PRAWDZIWY_MERCHANT_ID');
define('P24_POS_ID', 'PRAWDZIWY_POS_ID');
define('P24_CRC', 'PRAWDZIWY_KLUCZ_CRC');
define('P24_API_KEY', 'PRAWDZIWY_KLUCZ_API');
```

To wszystko — żadnych innych zmian w kodzie nie potrzeba.

## Krok 5 — Wgranie plików na serwer

Wgraj **całą** zawartość folderu `lowisko-szachty/` (łącznie z `api/`, `config/`,
`sql/` — choć `sql/` możesz usunąć z serwera po imporcie, nie jest potrzebny
do działania strony) na swój hosting, np. przez FTP lub menadżer plików w panelu.

## Jak to działa w skrócie

```
Wędkarz wybiera zakres dat na stanowisku
         ↓
Formularz wysyła dane do api/utworz-rezerwacje.php
         ↓
Backend sprawdza, czy termin jest wolny (baza danych)
         ↓
Tworzy rezerwację ze statusem "oczekująca" (blokuje termin na 15 minut)
         ↓
Inicjuje transakcję w Przelewy24 i przekierowuje wędkarza do płatności
         ↓
Wędkarz płaci (BLIK / karta / przelew)
         ↓
Przelewy24 wywołuje automatycznie api/webhook-platnosc.php
         ↓
Backend weryfikuje płatność i zmienia status na "potwierdzona"
         ↓
Termin staje się trwale czerwony w kalendarzu dla wszystkich
```

Jeśli wędkarz nie dokończy płatności w ciągu 15 minut, rezerwacja automatycznie
oznaczana jest jako wygasła i termin wraca do bycia wolnym (dzieje się to
przy każdym sprawdzeniu dostępności — nie wymaga to dodatkowego "crona",
choć możesz taki dodać dla porządku, jeśli Twój hosting na to pozwala).

## Bezpieczeństwo

- Folder `config/` zawiera dane logowania do bazy i klucze API — nie udostępniaj
  tego pliku publicznie i nie wrzucaj go do publicznych repozytoriów (np. GitHub)
  bez wcześniejszego usunięcia prawdziwych danych.
- Webhook (`webhook-platnosc.php`) weryfikuje podpis (sign) każdego żądania
  z Przelewy24, więc nikt z zewnątrz nie może podszyć się pod prawdziwą płatność.
- Wszystkie zapytania do bazy danych używają przygotowanych zapytań (PDO
  prepared statements), co chroni przed atakami SQL injection.

## Pytania / problemy

Jeśli coś nie działa, najczęstsze przyczyny to:
- Złe dane w `config/config.php` (literówka w haśle do bazy)
- Hosting blokuje wychodzące połączenia cURL do przelewy24.pl (rzadkie, ale
  zdarza się na bardzo budżetowych hostingach — warto zapytać dział pomocy)
- Adres `SITE_URL` nie zgadza się z prawdziwym adresem strony, więc webhook
  nie trafia do właściwego miejsca
