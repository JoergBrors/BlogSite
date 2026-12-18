// Setzt das gespeicherte Theme vor dem ersten Paint (ADR-013). Gespeichert wird nur die Auswahl "light" oder "dark".
try {
  const t = localStorage.getItem('bds-theme');
  if (t === 'light' || t === 'dark') document.documentElement.dataset.theme = t;
} catch { /* Speicher gesperrt: System-Standard */ }
