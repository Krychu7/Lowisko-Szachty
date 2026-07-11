-- ============================================
-- ŁOWISKO SZACHTY — Schemat bazy danych
-- System rezerwacji online z przedpłatą
-- ============================================
-- Import: zaloguj się do phpMyAdmin (lub innego klienta MySQL)
-- na swoim hostingu i zaimportuj ten plik jako nową bazę danych.
-- ============================================

CREATE DATABASE IF NOT EXISTS lowisko_szachty
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_polish_ci;

USE lowisko_szachty;

-- --------------------------------------------
-- Tabela: stanowiska
-- 20 fizycznych stanowisk wędkarskich
-- --------------------------------------------
CREATE TABLE stanowiska (
  id INT PRIMARY KEY,               -- numer stanowiska 1-20
  aktywne TINYINT(1) NOT NULL DEFAULT 1,  -- czy stanowisko jest dostępne do rezerwacji (np. wyłącz na czas remontu)
  opis VARCHAR(255) DEFAULT NULL
) ENGINE=InnoDB;

INSERT INTO stanowiska (id) VALUES
(1),(2),(3),(4),(5),(6),(7),(8),(9),(10),
(11),(12),(13),(14),(15),(16),(17),(18),(19),(20);

-- --------------------------------------------
-- Tabela: rezerwacje
-- Każdy wiersz to jedna rezerwacja zakresu dat na jednym stanowisku.
--
-- status:
--   'oczekujaca'  -> rezerwacja założona, czeka na płatność (blokuje termin tymczasowo)
--   'potwierdzona'-> płatność przeszła, termin trwale zajęty (czerwony w kalendarzu)
--   'wygasla'     -> nieopłacona w ciągu 15 minut, termin zwolniony automatycznie
--   'anulowana'   -> ręcznie anulowana przez opiekuna łowiska
-- --------------------------------------------
CREATE TABLE rezerwacje (
  id INT AUTO_INCREMENT PRIMARY KEY,
  stanowisko_id INT NOT NULL,
  data_od DATE NOT NULL,
  data_do DATE NOT NULL,            -- ostatni dzień włącznie

  -- dane wędkarza
  imie_nazwisko VARCHAR(150) NOT NULL,
  telefon VARCHAR(30) NOT NULL,
  email VARCHAR(150) NOT NULL,
  liczba_osob INT NOT NULL DEFAULT 1,

  -- wybór z cennika (zapisany jako JSON, np. [{"usluga":"wedkowanie_dobowe_2","cena":160}])
  pozycje_cennika JSON DEFAULT NULL,

  -- kwoty
  kwota_calkowita DECIMAL(10,2) NOT NULL DEFAULT 0,   -- pełna szacowana kwota za usługę (informacyjna)
  kwota_przedplaty DECIMAL(10,2) NOT NULL,            -- wyliczona przedpłata wg stawek (30/50/100/200 zł na osobę)

  status ENUM('oczekujaca','potwierdzona','wygasla','anulowana') NOT NULL DEFAULT 'oczekujaca',

  -- token sesji rezerwacji - używany do sprawdzania statusu płatności przez frontend
  token VARCHAR(64) NOT NULL UNIQUE,

  utworzono DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  wygasa_o DATETIME NOT NULL,        -- utworzono + 15 minut; po tym czasie cron/sprawdzenie oznacza jako 'wygasla'
  potwierdzono_o DATETIME DEFAULT NULL,

  FOREIGN KEY (stanowisko_id) REFERENCES stanowiska(id),
  INDEX idx_stanowisko_daty (stanowisko_id, data_od, data_do),
  INDEX idx_status (status),
  INDEX idx_token (token)
) ENGINE=InnoDB;

-- --------------------------------------------
-- Tabela: platnosci
-- Log transakcji Przelewy24 powiązanych z rezerwacją.
-- --------------------------------------------
CREATE TABLE platnosci (
  id INT AUTO_INCREMENT PRIMARY KEY,
  rezerwacja_id INT NOT NULL,

  p24_session_id VARCHAR(100) NOT NULL,   -- nasz unikalny identyfikator sesji wysłany do P24
  p24_order_id VARCHAR(100) DEFAULT NULL, -- order_id zwrócony przez P24 po sukcesie
  kwota DECIMAL(10,2) NOT NULL,
  waluta VARCHAR(3) NOT NULL DEFAULT 'PLN',

  status ENUM('utworzona','zweryfikowana','blad') NOT NULL DEFAULT 'utworzona',

  surowa_odpowiedz TEXT DEFAULT NULL,     -- pełna odpowiedź webhooka P24 (do diagnostyki)

  utworzono DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  zaktualizowano DATETIME DEFAULT NULL,

  FOREIGN KEY (rezerwacja_id) REFERENCES rezerwacje(id),
  INDEX idx_session (p24_session_id)
) ENGINE=InnoDB;

-- --------------------------------------------
-- Widok pomocniczy: aktywne (blokujące) rezerwacje
-- Czyli te, które powinny pokazywać się jako "zarezerwowane" (czerwone) w kalendarzu:
-- potwierdzone ZAWSZE + oczekujące, które jeszcze nie wygasły (żeby nikt inny nie zarezerwował w międzyczasie)
-- --------------------------------------------
CREATE VIEW v_blokujace_rezerwacje AS
SELECT *
FROM rezerwacje
WHERE status = 'potwierdzona'
   OR (status = 'oczekujaca' AND wygasa_o > NOW());
