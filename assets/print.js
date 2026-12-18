document.querySelectorAll('svg[data-c]').forEach(s => { JsBarcode(s, s.dataset.c, {format: 'CODE128', displayValue: false, margin: 0, height: 40, width: 2}); s.setAttribute('preserveAspectRatio', 'none'); s.removeAttribute('width'); s.removeAttribute('height'); s.style.transform = ''; });
document.getElementById('pr').onclick = () => print();
