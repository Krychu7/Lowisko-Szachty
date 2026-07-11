// ============================================
// ŁOWISKO SZACHTY — Główny skrypt
// ============================================

// Mobile menu toggle
function toggleMenu() {
  document.getElementById('mobileMenu').classList.toggle('open');
}
function closeMenu() {
  const m = document.getElementById('mobileMenu');
  if (m) m.classList.remove('open');
}

// Scroll reveal
document.addEventListener('DOMContentLoaded', () => {
  const obs = new IntersectionObserver((entries) => {
    entries.forEach(e => { if (e.isIntersecting) e.target.classList.add('visible'); });
  }, { threshold: 0.08, rootMargin: '0px 0px -40px 0px' });
  document.querySelectorAll('.reveal').forEach(el => obs.observe(el));
});

// Contact form
function handleSubmit(e) {
  e.preventDefault();
  const btn = e.target.querySelector('.form-submit');
  const successBox = e.target.querySelector('.form-success');
  if (btn) {
    btn.textContent = 'Wysyłanie...';
    btn.disabled = true;
  }
  setTimeout(() => {
    if (btn) btn.style.display = 'none';
    if (successBox) successBox.style.display = 'block';
  }, 900);
}
