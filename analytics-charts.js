/* GreenCity – yearly / monthly charts (Chart.js, works offline) */
(function () {
  var el = document.getElementById('year-chart-data');
  if (!el || typeof Chart === 'undefined') { return; }
  var D = JSON.parse(el.textContent);
  var ORANGE = '#e8731a', ORANGE_L = 'rgba(232,115,26,0.18)', BLUE = '#2563eb', BLUE_L = 'rgba(37,99,235,0.18)';
  var MIX = ['#e8731a', '#2563eb', '#f59e0b', '#60a5fa', '#c95f0f', '#1e40af', '#fdba74', '#93c5fd', '#9a3412', '#3b82f6'];
  Chart.defaults.font.family = '"DM Sans", Arial, sans-serif';
  Chart.defaults.color = '#4b5a53';
  var made = {};
  function mk(id, cfg) {
    var c = document.getElementById('ychart-' + id);
    if (!c) { return; }
    var ds = cfg.data.datasets, total = 0;
    ds.forEach(function (d) { d.data.forEach(function (v) { total += Number(v) || 0; }); });
    if ((cfg.type === 'pie' || cfg.type === 'doughnut' || cfg.type === 'polarArea' || cfg.options && cfg.options.indexAxis === 'y') && total === 0) {
      c.parentNode.innerHTML = '<p class="muted" style="text-align:center;padding-top:110px">No records for this period yet.</p>';
      return;
    }
    cfg.options = Object.assign({ responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }, cfg.options || {});
    made[id] = new Chart(c, cfg);
  }
  var axes = { y: { beginAtZero: true, ticks: { precision: 0 }, grid: { color: '#eef2ef' } }, x: { grid: { display: false } } };
  var legend = { legend: { display: true, position: 'bottom' } };

  mk('complaints', { type: 'bar', data: { labels: D.labels, datasets: [{ label: 'Complaints', data: D.complaints, backgroundColor: ORANGE, borderRadius: 6 }] }, options: { scales: axes } });
  mk('waste', { type: 'line', data: { labels: D.labels, datasets: [{ label: 'Waste (kg)', data: D.waste, borderColor: ORANGE, backgroundColor: ORANGE, tension: 0.3, pointRadius: 4 }] }, options: { scales: axes } });
  mk('trips', { type: 'line', data: { labels: D.labels, datasets: [{ label: 'Trips', data: D.trips, borderColor: BLUE, backgroundColor: BLUE_L, fill: true, tension: 0.35 }] }, options: { scales: axes } });
  var stColors = { 'Pending': '#fdba74', 'In Progress': BLUE, 'Resolved': ORANGE };
  mk('status', { type: 'bar', data: { labels: D.labels, datasets: Object.keys(D.status).map(function (k) { return { label: k, data: D.status[k], backgroundColor: stColors[k] || '#93c5fd' }; }) },
    options: { plugins: legend, scales: { x: { stacked: true, grid: { display: false } }, y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } } } } });
  mk('maint', { type: 'bar', data: { labels: D.labels, datasets: [{ label: 'Maintenance records', data: D.maint, backgroundColor: BLUE, borderRadius: 6 }] }, options: { scales: axes } });
  mk('disposed', { type: 'line', data: { labels: D.labels, datasets: [{ label: 'Disposed (kg)', data: D.disposed, borderColor: BLUE, backgroundColor: BLUE, tension: 0.3, borderDash: [6, 4], pointRadius: 4 }] }, options: { scales: axes } });
  mk('pie', { type: 'pie', data: { labels: D.pie.labels, datasets: [{ data: D.pie.values, backgroundColor: MIX }] }, options: { plugins: { legend: { display: true, position: 'right' } } } });
  mk('donut', { type: 'doughnut', data: { labels: D.donut.labels, datasets: [{ data: D.donut.values, backgroundColor: [ORANGE, BLUE, '#f59e0b'] }] }, options: { cutout: '60%', plugins: { legend: { display: true, position: 'right' } } } });
  mk('wards', { type: 'bar', data: { labels: D.wards.labels, datasets: [{ label: 'Waste (kg)', data: D.wards.values, backgroundColor: D.wards.values.map(function (v, i) { return i % 2 ? BLUE : ORANGE; }), borderRadius: 5 }] },
    options: { indexAxis: 'y', scales: { x: { beginAtZero: true }, y: { grid: { display: false } } } } });
  mk('vtype', { type: 'polarArea', data: { labels: D.vtype.labels, datasets: [{ data: D.vtype.values, backgroundColor: ['rgba(232,115,26,0.75)', 'rgba(37,99,235,0.75)', 'rgba(245,158,11,0.75)'] }] }, options: { plugins: { legend: { display: true, position: 'bottom' } } } });
  if (D.cmp) {
    ['c', 'w'].forEach(function (k) {
      mk('cmp' + k, { type: 'line', data: { labels: D.labels, datasets: [
        { label: String(D.cmp.now), data: D.cmp[k][0], borderColor: ORANGE, backgroundColor: ORANGE, tension: 0.3 },
        { label: String(D.cmp.prev), data: D.cmp[k][1], borderColor: BLUE, backgroundColor: BLUE, tension: 0.3, borderDash: [5, 4] }] },
        options: { plugins: legend, scales: axes } });
    });
  }
  document.querySelectorAll('[data-ydownload]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var ch = made[btn.getAttribute('data-ydownload')]; if (!ch) { return; }
      var a = document.createElement('a');
      a.download = (ch.canvas.getAttribute('data-title') || 'chart').toLowerCase().replace(/[^a-z0-9]+/g, '-') + '.png';
      a.href = ch.toBase64Image('image/png', 1); a.click();
    });
  });
})();
