'use strict';
// Confirma las acciones delicadas y mantiene al día la pantalla de inicio.
document.addEventListener('submit', (e) => {
  const texto = e.target.dataset.confirmar;
  if (texto && !confirm(texto)) { e.preventDefault(); return; }
  const boton = e.target.querySelector('button');
  if (boton && e.target.method === 'post') setTimeout(() => { boton.disabled = true; }, 0);
});
const vivo = document.getElementById('vivo');
if (vivo) {
  setInterval(async () => {
    if (document.hidden || vivo.contains(document.activeElement)) return;
    try {
      const r = await fetch('/?parcial=1');
      if (r.status === 401) { location.href = '/ingresar'; return; }
      if (r.ok) vivo.innerHTML = await r.text();
    } catch { /* sin red: se reintenta en la próxima vuelta */ }
  }, Number(vivo.dataset.cada) * 1000);
}
