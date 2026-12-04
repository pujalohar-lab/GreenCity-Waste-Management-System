/* =====================================================================
   GreenCity – small helper scripts
   Charts: orange, horizontal bars with counts (PNG download on the staff dashboard)
   ===================================================================== */
document.addEventListener('DOMContentLoaded', function () {

  /* ---------- Horizontal orange bar charts ---------- */
  var ORANGE = '#e8731a';

  function drawChart(canvas) {
    var labels = JSON.parse(canvas.getAttribute('data-labels') || '[]');
    var values = JSON.parse(canvas.getAttribute('data-values') || '[]');
    var many = labels.length > 12;                 // 41 wards -> slimmer rows
    var rowH = many ? 26 : 38, padT = 8, padB = 28, padL = many ? 80 : 120, padR = 40;
    var width = Math.max(canvas.parentNode.clientWidth - 36, 240);
    var height = padT + padB + labels.length * rowH;
    var ratio = window.devicePixelRatio || 1;

    canvas.width = width * ratio;
    canvas.height = height * ratio;
    canvas.style.width = width + 'px';
    canvas.style.height = height + 'px';

    var ctx = canvas.getContext('2d');
    ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
    ctx.fillStyle = '#ffffff';                 // white background (also in the PNG)
    ctx.fillRect(0, 0, width, height);

    var max = Math.max.apply(null, values.concat([1]));
    var step = max <= 5 ? 1 : Math.ceil(max / 5);
    var axisMax = Math.ceil(max / step) * step;
    var plotW = width - padL - padR;

    ctx.font = '12px "DM Sans", Arial, sans-serif';
    ctx.textBaseline = 'middle';

    // vertical grid lines + axis numbers
    ctx.strokeStyle = '#e9eee9';
    ctx.fillStyle = '#6e7c75';
    ctx.textAlign = 'center';
    for (var t = 0; t <= axisMax; t += step) {
      var x = padL + (t / axisMax) * plotW;
      ctx.beginPath(); ctx.moveTo(x, padT); ctx.lineTo(x, height - padB); ctx.stroke();
      ctx.fillText(String(t), x, height - padB + 14);
    }

    // bars
    labels.forEach(function (label, i) {
      var y = padT + i * rowH;
      var barH = many ? 18 : 24;
      var by = y + (rowH - barH) / 2;
      var w = (values[i] / axisMax) * plotW;

      ctx.textAlign = 'right';
      ctx.fillStyle = '#182923';
      ctx.fillText(label, padL - 10, y + rowH / 2);

      ctx.fillStyle = ORANGE;
      ctx.fillRect(padL, by, Math.max(w, 0), barH);

      // count written on the bar (inside if it fits, otherwise just after it)
      var txt = String(values[i]);
      ctx.font = 'bold 13px "DM Sans", Arial, sans-serif';
      if (w >= 28) {
        ctx.fillStyle = '#ffffff'; ctx.textAlign = 'right';
        ctx.fillText(txt, padL + w - 8, y + rowH / 2);
      } else {
        ctx.fillStyle = '#182923'; ctx.textAlign = 'left';
        ctx.fillText(txt, padL + w + 6, y + rowH / 2);
      }
      ctx.font = '12px "DM Sans", Arial, sans-serif';
    });
  }

  var canvases = document.querySelectorAll('canvas.hchart');
  function drawAll() { canvases.forEach(drawChart); }
  drawAll();
  var timer;
  window.addEventListener('resize', function () { clearTimeout(timer); timer = setTimeout(drawAll, 150); });

  // Download PNG buttons
  document.querySelectorAll('[data-download]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var canvas = btn.closest('.chart-card').querySelector('canvas.hchart');
      var link = document.createElement('a');
      link.download = (canvas.getAttribute('data-title') || 'chart').toLowerCase().replace(/[^a-z0-9]+/g, '-') + '.png';
      link.href = canvas.toDataURL('image/png');
      link.click();
    });
  });
});
