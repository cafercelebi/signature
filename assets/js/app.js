/* Signature CRM – charts & small UI helpers */
(function () {
  'use strict';

  // Confirm buttons
  document.querySelectorAll('[data-confirm]').forEach(function (el) {
    el.addEventListener('click', function (e) {
      if (!window.confirm(el.getAttribute('data-confirm'))) e.preventDefault();
    });
  });

  // Close mobile nav when clicking a link
  document.querySelectorAll('.sidebar a').forEach(function (a) {
    a.addEventListener('click', function () { document.body.classList.remove('nav-open'); });
  });

  // Disable submit buttons after submit (long-running sync/crawl)
  document.querySelectorAll('form').forEach(function (f) {
    f.addEventListener('submit', function () {
      var b = f.querySelector('button[type=submit]');
      if (b && f.method.toLowerCase() === 'post') {
        setTimeout(function () { b.disabled = true; b.style.opacity = .7; b.textContent = 'Working… please wait'; }, 10);
      }
    });
  });

  if (!window.Chart) return;

  Chart.defaults.font.family = "'Inter', system-ui, sans-serif";
  Chart.defaults.color = '#64748b';
  Chart.defaults.plugins.legend.labels.usePointStyle = true;
  Chart.defaults.plugins.legend.labels.boxWidth = 8;
  Chart.defaults.plugins.tooltip.backgroundColor = '#0f172a';
  Chart.defaults.plugins.tooltip.padding = 10;
  Chart.defaults.plugins.tooltip.cornerRadius = 8;

  function grad(ctx, c1, c2) {
    var g = ctx.createLinearGradient(0, 0, 0, ctx.canvas.clientHeight || 300);
    g.addColorStop(0, c1); g.addColorStop(1, c2);
    return g;
  }
  var grid = { color: 'rgba(148,163,184,.15)', drawBorder: false };

  // Page charts: <canvas data-chart='{"type":..,"data":..,"options":..}'>
  document.querySelectorAll('canvas[data-chart]').forEach(function (c) {
    var cfg = JSON.parse(c.getAttribute('data-chart'));
    cfg.options = Object.assign({ maintainAspectRatio: false, interaction: { mode: 'index', intersect: false } }, cfg.options || {});
    new Chart(c.getContext('2d'), cfg);
  });

  if (!window.DASH) return;
  var D = window.DASH, S = D.series;

  var el = document.getElementById('chartGsc');
  if (el) {
    var ctx = el.getContext('2d');
    new Chart(ctx, {
      type: 'line',
      data: {
        labels: S.labels,
        datasets: [
          { label: 'Clicks', data: S.clicks, yAxisID: 'y', borderColor: '#6d4aff', backgroundColor: grad(ctx, 'rgba(109,74,255,.35)', 'rgba(109,74,255,0)'),
            fill: true, tension: .35, borderWidth: 2.5, pointRadius: 0, pointHoverRadius: 5 },
          { label: 'Impressions', data: S.impr, yAxisID: 'y1', borderColor: '#00c2ff', backgroundColor: 'transparent',
            tension: .35, borderWidth: 2, borderDash: [5, 4], pointRadius: 0, pointHoverRadius: 5 },
          { label: 'Work done', work: true, data: (S.work || []).map(function (w, i) { return w.length ? S.clicks[i] || 0 : null; }), yAxisID: 'y',
            showLine: false, pointStyle: 'rectRot', pointRadius: 7, pointHoverRadius: 9, borderColor: '#fff', borderWidth: 2, backgroundColor: '#f59e0b' }
        ]
      },
      options: {
        maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
        plugins: { tooltip: { filter: function (i) { return !i.dataset.work || i.raw !== null; }, callbacks: { label: function (c) {
          return c.dataset.work ? S.work[c.dataIndex].map(function (t) { return 'Work: ' + t; }) : c.dataset.label + ': ' + c.formattedValue;
        } } } },
        scales: {
          x: { grid: { display: false }, ticks: { maxTicksLimit: 10 } },
          y: { beginAtZero: true, grid: grid, title: { display: true, text: 'Clicks' } },
          y1: { beginAtZero: true, position: 'right', grid: { display: false }, title: { display: true, text: 'Impressions' } }
        }
      }
    });
  }

  el = document.getElementById('chartGa');
  if (el) {
    ctx = el.getContext('2d');
    new Chart(ctx, {
      type: 'bar',
      data: {
        labels: S.labels,
        datasets: [
          { type: 'line', label: 'Organic sessions', data: S.organic, borderColor: '#10b981', backgroundColor: '#10b981',
            tension: .35, borderWidth: 2.5, pointRadius: 0, pointHoverRadius: 5, order: 0 },
          { type: 'line', label: 'Paid sessions (ads)', data: S.paid, borderColor: '#6d4aff', backgroundColor: '#6d4aff',
            tension: .35, borderWidth: 2.5, pointRadius: 0, pointHoverRadius: 5, order: 0 },
          { label: 'All sessions', data: S.sessions, backgroundColor: grad(ctx, 'rgba(245,158,11,.85)', 'rgba(244,63,94,.55)'),
            borderRadius: 6, maxBarThickness: 18, order: 1 }
        ]
      },
      options: {
        maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
        scales: { x: { grid: { display: false }, ticks: { maxTicksLimit: 10 } }, y: { beginAtZero: true, grid: grid } }
      }
    });
  }

  el = document.getElementById('chartChannels');
  if (el && D.channels && D.channels.length) {
    var palette = ['#6d4aff', '#00c2ff', '#10b981', '#f59e0b', '#f43f5e', '#a855f7', '#14b8a6', '#64748b', '#eab308', '#0ea5e9'];
    new Chart(el.getContext('2d'), {
      type: 'doughnut',
      data: {
        labels: D.channels.map(function (c) { return c.channel; }),
        datasets: [{ data: D.channels.map(function (c) { return +c.sessions; }), backgroundColor: palette, borderWidth: 3, borderColor: '#fff', hoverOffset: 8 }]
      },
      options: { maintainAspectRatio: false, cutout: '68%', plugins: { legend: { position: 'bottom' } } }
    });
  } else if (el) {
    el.parentNode.innerHTML = '<div class="empty">No channel data yet.</div>';
  }
})();
