// ============================================
// ŁOWISKO SZACHTY — Kalendarz rezerwacji (wybór zakresu dat)
// ============================================
// Ten skrypt:
//  1. Pobiera z API listę zajętych dni dla danego stanowiska
//  2. Pozwala kliknąć dzień startowy, a potem dzień końcowy (zakres)
//  3. Blokuje zaznaczanie zakresów, które nachodzą na dni zajęte
//  4. Po wybraniu zakresu pokazuje formularz rezerwacji z cennikiem
//  5. Wysyła dane do API i przekierowuje na stronę płatności Przelewy24
// ============================================

const MONTH_NAMES = [
  'Styczeń','Luty','Marzec','Kwiecień','Maj','Czerwiec',
  'Lipiec','Sierpień','Wrzesień','Październik','Listopad','Grudzień'
];
const DOW_NAMES = ['P','W','Ś','C','P','S','N'];

let calMonths = [];
let reservedDates = new Set();   // wypełniane z API
let standId = null;
let rangeStart = null;  // 'YYYY-MM-DD' lub null
let rangeEnd = null;

// Stawki za wędkowanie dobowe (zgodnie z cennikiem łowiska):
//  - 1 osoba na stanowisku: 160 zł/dobę (ta jedna osoba płaci 160 zł)
//  - 2 lub więcej osób na stanowisku: 125 zł/dobę OD KAŻDEJ osoby
// Zezwolenia DZIENNE (1 doba) nie są dostępne online — tylko telefonicznie.
const STAWKA_DOBOWA_1_OSOBA = 160;
const STAWKA_DOBOWA_2PLUS_OSOBY = 125;
const MIN_DOB_ONLINE = 2; // minimalna liczba dób do rezerwacji online (zezwolenie dzienne = tylko telefon)

// Dodatkowe usługi (wynajem sprzętu itp.) — NIE obejmuje zezwoleń na wędkowanie,
// bo te liczone są automatycznie na podstawie liczby dób i osób (patrz obliczKosztWedkowania).
const DODATKI_OPCJE = [
  { id: 'osoba_towarzyszaca', nazwa: 'Osoba towarzysząca bez prawa wędkowania (zł/doba)', cena: 30 },
  { id: 'prad', nazwa: 'Ryczałt za zużycie prądu (zł/doba/punkt)', cena: 20 },
  { id: 'silnik', nazwa: 'Wynajęcie silnika elektrycznego HasWing Osapian 40 lbs (zł/doba)', cena: 40 },
  { id: 'akumulator', nazwa: 'Wynajęcie akumulatora żelowego min. 80 Ah (zł/doba)', cena: 40 },
  { id: 'echosonda', nazwa: 'Wynajęcie echosondy Garmin Striker 4 Plus (zł/doba)', cena: 40 },
  { id: 'lodka', nazwa: 'Wynajęcie łódki RC La Boat Barracuda (zł/doba)', cena: 85 },
  { id: 'tyczka', nazwa: 'Wynajęcie tyczki do badania dna Anaconda Ground Stick (zł/doba)', cena: 10 },
  { id: 'kemping', nazwa: 'Wynajęcie kempingu 2-3 os. (zł/doba, firma zewnętrzna)', cena: 120 },
  { id: 'szkolenie', nazwa: 'Usługa szkolenia (zł/godzinę)', cena: 60 },
];

function initCalendars(startYear, startMonth) {
  calMonths = [
    { year: startYear, month: startMonth },
    { year: startMonth === 11 ? startYear + 1 : startYear, month: startMonth === 11 ? 0 : startMonth + 1 }
  ];
  renderCalendars();
}

function shiftCalendars(delta) {
  let { year, month } = calMonths[0];
  month += delta;
  if (month < 0) { month = 11; year--; }
  if (month > 11) { month = 0; year++; }
  initCalendars(year, month);
}

function dateKey(year, month, day) {
  return `${year}-${String(month + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function isReserved(key) {
  return reservedDates.has(key);
}

function isInSelectedRange(key) {
  if (!rangeStart) return false;
  const end = rangeEnd || rangeStart;
  const [s, e] = rangeStart <= end ? [rangeStart, end] : [end, rangeStart];
  return key >= s && key <= e;
}

function todayKey() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;
}

function renderCalendars() {
  for (let i = 0; i < 2; i++) {
    const { year, month } = calMonths[i];
    const container = document.getElementById('cal-' + i);
    if (!container) continue;

    const firstDay = new Date(year, month, 1);
    let startDow = firstDay.getDay();
    startDow = (startDow + 6) % 7;
    const daysInMonth = new Date(year, month + 1, 0).getDate();
    const todK = todayKey();

    let html = `
      <div class="month-head">
        <button class="month-nav-btn" onclick="shiftCalendars(-1)" aria-label="Poprzedni miesiąc">‹</button>
        <h4>${MONTH_NAMES[month]} ${year}</h4>
        <button class="month-nav-btn" onclick="shiftCalendars(1)" aria-label="Następny miesiąc">›</button>
      </div>
      <div class="cal-grid">
    `;
    DOW_NAMES.forEach(d => { html += `<div class="cal-dow">${d}</div>`; });

    for (let e = 0; e < startDow; e++) html += `<div class="cal-day empty"></div>`;

    for (let day = 1; day <= daysInMonth; day++) {
      const key = dateKey(year, month, day);
      const reserved = isReserved(key);
      const isPast = key < todK;
      const classes = ['cal-day'];
      if (reserved || isPast) classes.push('reserved');
      if (key === todK) classes.push('today');
      if (key === rangeStart || key === rangeEnd) classes.push(rangeEnd && key === rangeStart ? 'range-start' : (key === rangeEnd ? 'range-end' : 'range-start'));
      else if (isInSelectedRange(key)) classes.push('in-range');

      const clickable = !(reserved || isPast);
      html += `<div class="${classes.join(' ')}" ${clickable ? `onclick="onDayClick('${key}')"` : ''}>${day}</div>`;
    }

    html += `</div>`;
    container.innerHTML = html;
  }
}

function onDayClick(key) {
  if (!rangeStart || (rangeStart && rangeEnd)) {
    // Zaczynamy nowy wybór
    rangeStart = key;
    rangeEnd = null;
  } else {
    // Mamy już start, to jest drugie kliknięcie -> ustal koniec
    let s = rangeStart, e = key;
    if (e < s) { [s, e] = [e, s]; }

    // Sprawdź, czy w zakresie nie ma zarezerwowanych dni
    if (rangeHasReservedDay(s, e)) {
      showRangeWarning('Wybrany zakres zawiera dni już zarezerwowane. Wybierz inny termin.');
      rangeStart = key;
      rangeEnd = null;
      renderCalendars();
      return;
    }

    // Rezerwacja online dostępna tylko od zezwolenia DOBOWEGO (min. 2 doby).
    // Zezwolenie dzienne (1 doba) sprzedawane jest wyłącznie telefonicznie.
    if (countNights(s, e) < MIN_DOB_ONLINE) {
      showRangeWarning('Rezerwacja online dostępna jest od 2 dób. Zezwolenie dzienne (1 doba) można wykupić tylko telefonicznie: 507 503 100.');
      rangeStart = null;
      rangeEnd = null;
      renderCalendars();
      updateSelectedRangeDisplay();
      return;
    }

    rangeStart = s;
    rangeEnd = e;
    showBookingForm();
  }
  renderCalendars();
  updateSelectedRangeDisplay();
}

function rangeHasReservedDay(startKey, endKey) {
  const start = new Date(startKey);
  const end = new Date(endKey);
  for (let d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
    const k = `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,'0')}-${String(d.getDate()).padStart(2,'0')}`;
    if (reservedDates.has(k)) return true;
  }
  return false;
}

function countNights(startKey, endKey) {
  const start = new Date(startKey);
  const end = new Date(endKey || startKey);
  return Math.round((end - start) / (1000 * 60 * 60 * 24)) + 1;
}

function formatDatePL(key) {
  const [y, m, d] = key.split('-');
  return `${d}.${m}.${y}`;
}

function updateSelectedRangeDisplay() {
  const box = document.getElementById('selectedRangeBox');
  if (!box) return;
  if (!rangeStart) {
    box.style.display = 'none';
    return;
  }
  box.style.display = 'flex';
  const end = rangeEnd || rangeStart;
  document.getElementById('rangeValueText').textContent =
    rangeEnd ? `${formatDatePL(rangeStart)} → ${formatDatePL(rangeEnd)}` : `${formatDatePL(rangeStart)} (kliknij dzień końcowy)`;
  document.getElementById('rangeNightsText').textContent =
    rangeEnd ? `${countNights(rangeStart, rangeEnd)} ${countNights(rangeStart, rangeEnd) === 1 ? 'doba' : 'doby'}` : '';
}

function showRangeWarning(msg) {
  const hint = document.getElementById('calHint');
  if (hint) {
    hint.textContent = '⚠️ ' + msg;
    hint.style.background = '#fbe5e2';
    hint.style.color = '#8a3a30';
    setTimeout(() => {
      hint.textContent = 'Kliknij dzień początkowy, a następnie dzień końcowy, aby wybrać zakres rezerwacji.';
      hint.style.background = '';
      hint.style.color = '';
    }, 3500);
  }
}

function clearSelection() {
  rangeStart = null;
  rangeEnd = null;
  renderCalendars();
  updateSelectedRangeDisplay();
  document.getElementById('bookingFormSection').style.display = 'none';
}

function showBookingForm() {
  const section = document.getElementById('bookingFormSection');
  if (section) {
    section.style.display = 'block';
    section.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  recalculateDeposit();
}

// ---------- Budowanie listy dodatkowych usług (wynajem sprzętu) w formularzu ----------
function renderPricingOptions() {
  const wrap = document.getElementById('pricingPicker');
  if (!wrap) return;
  wrap.innerHTML = DODATKI_OPCJE.map(opt => `
    <label class="pricing-option">
      <input type="checkbox" value="${opt.id}" data-nazwa="${opt.nazwa}" data-cena="${opt.cena}" onchange="recalculateDeposit()">
      <div class="po-text">
        <div class="po-name">${opt.nazwa}</div>
      </div>
      <div class="po-price">${opt.cena} zł</div>
    </label>
  `).join('');
}

/**
 * Liczy koszt zezwolenia na wędkowanie dobowe wg cennika łowiska:
 *  - 1 osoba na stanowisku: 160 zł/dobę (płaci ta jedna osoba)
 *  - 2 lub więcej osób na stanowisku: 125 zł/dobę OD KAŻDEJ osoby
 *    (np. 2 osoby x 3 doby x 125 zł = 750 zł łącznie)
 */
function obliczKosztWedkowania(liczbaDob, liczbaOsob) {
  if (liczbaOsob <= 1) {
    return liczbaDob * STAWKA_DOBOWA_1_OSOBA;
  }
  return liczbaDob * STAWKA_DOBOWA_2PLUS_OSOBY * liczbaOsob;
}

// ---------- Przeliczanie kosztów (odzwierciedla logikę backendu, dla podglądu) ----------
// UWAGA: Przedpłata (kwota płatna online) liczona jest osobno od stawek 30/50/100/200 zł/osobę
// zgodnie z regulaminem przedpłat — to NIE jest to samo co koszt wędkowania.
function recalculateDeposit() {
  if (!rangeStart) return;
  const nights = countNights(rangeStart, rangeEnd || rangeStart);
  const liczbaOsobInput = document.getElementById('liczbaOsob');
  const liczbaOsob = liczbaOsobInput ? Math.max(1, parseInt(liczbaOsobInput.value || '1', 10)) : 1;

  // Przedpłata wymagana do potwierdzenia rezerwacji (stawka zależna od długości pobytu, per osoba)
  let stawkaPrzedplaty;
  if (nights <= 2) stawkaPrzedplaty = 50;
  else if (nights <= 4) stawkaPrzedplaty = 100;
  else stawkaPrzedplaty = 200;
  const przedplata = stawkaPrzedplaty * liczbaOsob;

  // Koszt samego wędkowania dobowego (informacyjnie, płatne na miejscu) — wg cennika:
  // 1 osoba = 160 zł/dobę; 2+ osób = 125 zł/dobę OD KAŻDEJ osoby
  const kosztWedkowania = obliczKosztWedkowania(nights, liczbaOsob);

  // Suma wybranych dodatków (wynajem sprzętu itp.) — te nie zależą od liczby dób, podawane jako stawka/doba lub jednostkowo
  let sumaDodatkow = 0;
  document.querySelectorAll('#pricingPicker input[type="checkbox"]:checked').forEach(cb => {
    sumaDodatkow += parseFloat(cb.dataset.cena);
  });

  const sumaCalkowita = kosztWedkowania + sumaDodatkow;

  document.getElementById('dsNights').textContent = `${nights} ${nights === 1 ? 'doba' : 'doby'}`;
  document.getElementById('dsPeople').textContent = liczbaOsob;
  document.getElementById('dsFishingCost').textContent = kosztWedkowania.toFixed(2) + ' zł';
  document.getElementById('dsServicesTotal').textContent = sumaDodatkow.toFixed(2) + ' zł';
  document.getElementById('dsGrandTotal').textContent = sumaCalkowita.toFixed(2) + ' zł';
  document.getElementById('dsDepositAmount').textContent = przedplata.toFixed(2) + ' zł';
}

// ---------- Wysyłka formularza ----------
async function submitBooking(e) {
  e.preventDefault();
  const errorBox = document.getElementById('formErrorBox');
  errorBox.style.display = 'none';

  if (!rangeStart || !rangeEnd) {
    errorBox.textContent = 'Wybierz zakres dat w kalendarzu powyżej.';
    errorBox.style.display = 'block';
    return;
  }

  const imie = document.getElementById('imieNazwisko').value.trim();
  const telefon = document.getElementById('telefon').value.trim();
  const email = document.getElementById('email').value.trim();
  const liczbaOsob = parseInt(document.getElementById('liczbaOsob').value || '1', 10);
  const nights = countNights(rangeStart, rangeEnd);

  const pozycjeCennika = [];

  // Automatycznie wyliczony koszt wędkowania dobowego (wg liczby dób i osób)
  const kosztWedkowania = obliczKosztWedkowania(nights, liczbaOsob);
  const stawkaInfo = liczbaOsob <= 1
    ? `Wędkowanie dobowe — 1 osoba na stanowisku (160 zł/doba × ${nights} ${nights === 1 ? 'doba' : 'doby'})`
    : `Wędkowanie dobowe — ${liczbaOsob} osoby na stanowisku (125 zł/doba/osobę × ${nights} ${nights === 1 ? 'doba' : 'doby'} × ${liczbaOsob} os.)`;
  pozycjeCennika.push({ usluga: stawkaInfo, cena: kosztWedkowania });

  // Dodatkowe usługi (wynajem sprzętu itp.)
  document.querySelectorAll('#pricingPicker input[type="checkbox"]:checked').forEach(cb => {
    pozycjeCennika.push({ usluga: cb.dataset.nazwa, cena: parseFloat(cb.dataset.cena) });
  });

  const submitBtn = document.getElementById('submitBookingBtn');
  submitBtn.classList.add('btn-loading');
  submitBtn.textContent = 'Przetwarzanie...';

  try {
    const resp = await fetch('../api/utworz-rezerwacje.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        stanowisko_id: standId,
        data_od: rangeStart,
        data_do: rangeEnd,
        imie_nazwisko: imie,
        telefon: telefon,
        email: email,
        liczba_osob: liczbaOsob,
        pozycje_cennika: pozycjeCennika,
      }),
    });
    const result = await resp.json();

    if (!result.ok) {
      errorBox.textContent = result.error || 'Coś poszło nie tak. Spróbuj ponownie.';
      errorBox.style.display = 'block';
      submitBtn.classList.remove('btn-loading');
      submitBtn.textContent = 'Przejdź do płatności →';
      return;
    }

    // Sukces - przekieruj do Przelewy24
    window.location.href = result.platnosc_url;

  } catch (err) {
    errorBox.textContent = 'Błąd połączenia z serwerem. Sprawdź internet i spróbuj ponownie, lub zadzwoń: 507 503 100.';
    errorBox.style.display = 'block';
    submitBtn.classList.remove('btn-loading');
    submitBtn.textContent = 'Przejdź do płatności →';
  }
}

// ---------- Inicjalizacja strony stanowiska ----------
async function initStandPage(id) {
  standId = id;
  renderPricingOptions();

  try {
    const resp = await fetch(`../api/dostepnosc.php?stanowisko=${id}`);
    const data = await resp.json();
    reservedDates = new Set(data.zarezerwowane || []);
  } catch (err) {
    console.error('Nie udało się pobrać dostępności:', err);
    // W razie błędu API kalendarz po prostu pokaże wszystko jako dostępne -
    // walidacja kolizji i tak nastąpi ponownie po stronie serwera przy rezerwacji.
  }

  const today = new Date();
  initCalendars(today.getFullYear(), today.getMonth());

  const form = document.getElementById('bookingForm');
  if (form) form.addEventListener('submit', submitBooking);

  const liczbaOsobInput = document.getElementById('liczbaOsob');
  if (liczbaOsobInput) liczbaOsobInput.addEventListener('input', recalculateDeposit);
}
