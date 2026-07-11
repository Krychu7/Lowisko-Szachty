<?php
/**
 * ============================================
 * Funkcje pomocnicze: przedpłata i walidacja
 * ============================================
 */

require_once __DIR__ . '/../config/config.php';

/**
 * Liczy ile dób obejmuje podany zakres dat (włącznie z dniem początkowym i końcowym).
 */
function liczbaDob(string $dataOd, string $dataDo): int {
  $start = new DateTime($dataOd);
  $end = new DateTime($dataDo);
  $diff = $start->diff($end);
  return $diff->days + 1;
}

/**
 * Liczy wymaganą przedpłatę na podstawie liczby dób i liczby osób.
 *
 * Stawki (zgodnie z cennikiem łowiska), per osoba wędkująca:
 *  - rezerwacja do 2 dób: 50 zł
 *  - rezerwacja do 4 dób: 100 zł
 *  - rezerwacja powyżej 4 dób: 200 zł
 *
 * UWAGA: Rezerwacja online dostępna jest TYLKO od zezwolenia dobowego (min. 2 doby).
 * Zezwolenia dzienne (1 doba) sprzedawane są wyłącznie telefonicznie, więc stawka
 * "dzienna" nigdy nie powinna być tu używana — patrz waliduj_minimalny_okres_online().
 */
function obliczPrzedplate(string $dataOd, string $dataDo, int $liczbaOsob): float {
  $liczbaDob = liczbaDob($dataOd, $dataDo);

  if ($liczbaDob <= 2) {
    $stawka = STAWKA_PRZEDPLATY['do_2_dob'];
  } elseif ($liczbaDob <= 4) {
    $stawka = STAWKA_PRZEDPLATY['do_4_dob'];
  } else {
    $stawka = STAWKA_PRZEDPLATY['powyzej_4'];
  }

  return $stawka * max(1, $liczbaOsob);
}

/**
 * Liczy koszt samego zezwolenia na wędkowanie dobowe (informacyjny - płatny na miejscu),
 * zgodnie z cennikiem łowiska:
 *  - 1 osoba na stanowisku: 160 zł/dobę (płaci ta jedna osoba)
 *  - 2 lub więcej osób na stanowisku: 125 zł/dobę OD KAŻDEJ osoby
 */
function obliczKosztWedkowania(int $liczbaDob, int $liczbaOsob): float {
  if ($liczbaOsob <= 1) {
    return $liczbaDob * 160;
  }
  return $liczbaDob * 125 * $liczbaOsob;
}

/**
 * Rezerwacja online dostępna jest tylko od zezwolenia dobowego (minimum 2 doby).
 * Zezwolenia dzienne (1 doba) są sprzedawane wyłącznie telefonicznie.
 * Zwraca true, jeśli okres jest wystarczająco długi do rezerwacji online.
 */
function spelniaMinimalnyOkresOnline(string $dataOd, string $dataDo): bool {
  return liczbaDob($dataOd, $dataDo) >= 2;
}

/**
 * Sprawdza, czy podany zakres dat koliduje z istniejącą blokującą rezerwacją
 * na danym stanowisku. Zwraca true, jeśli termin jest WOLNY (brak kolizji).
 */
function terminJestWolny(PDO $pdo, int $stanowiskoId, string $dataOd, string $dataDo): bool {
  // Najpierw wygaś przeterminowane rezerwacje oczekujące
  $pdo->exec("UPDATE rezerwacje SET status = 'wygasla' WHERE status = 'oczekujaca' AND wygasa_o <= NOW()");

  $stmt = $pdo->prepare("
    SELECT COUNT(*) AS ile
    FROM v_blokujace_rezerwacje
    WHERE stanowisko_id = :sid
      AND data_od <= :data_do
      AND data_do >= :data_od
  ");
  $stmt->execute([
    'sid' => $stanowiskoId,
    'data_od' => $dataOd,
    'data_do' => $dataDo,
  ]);
  $row = $stmt->fetch();
  return ((int)$row['ile']) === 0;
}

/**
 * Generuje bezpieczny, losowy token do śledzenia statusu rezerwacji
 * (używany w linku powrotnym z Przelewy24 i w odpytywaniu statusu z frontendu).
 */
function generujToken(): string {
  return bin2hex(random_bytes(32));
}
