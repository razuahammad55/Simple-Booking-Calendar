/*
 * Design preview behaviour.
 *
 * Deliberately mirrors the rules in public/js/frontend.js:
 *   - a stay occupies [check_in, check_out), so check-out day is free
 *   - a range may not cross a booked / synced / blocked night
 *   - minimum stay is enforced
 *   - the total = nights x nightly rate
 *
 * No network calls: availability is faked locally.
 */
(function () {
  'use strict';

  var root = document.querySelector('.bbe-booking');
  if (!root) return;

  var YEAR = parseInt(root.dataset.year, 10);
  var MONTH = parseInt(root.dataset.month, 10);
  var MIN_NIGHTS = parseInt(root.dataset.minNights, 10) || 2;
  var CURRENCY = root.dataset.currency || '$';
  var RATE = parseFloat(root.dataset.rate) || 0;

  var body = document.getElementById('bbe-cal-body');
  var monthLabel = document.getElementById('bbe-cal-month');
  var sumIn = document.getElementById('bbe-sum-in');
  var sumOut = document.getElementById('bbe-sum-out');
  var totalRow = document.getElementById('bbe-summary-total');
  var totalLabel = document.getElementById('bbe-total-label');
  var totalAmount = document.getElementById('bbe-total-amount');
  var hint = document.getElementById('bbe-hint');
  var form = document.getElementById('bbe-request-form');
  var result = document.getElementById('bbe-result');

  var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
    'August', 'September', 'October', 'November', 'December'];
  var DOW = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

  // --- fake availability -------------------------------------------------
  // Owner booking + an Airbnb-synced booking, exactly like the real feed.
  var manual = ['2026-12-05', '2026-12-06'];
  var synced = ['2026-12-18', '2026-12-19', '2026-12-20'];

  function pad(n) { return n < 10 ? '0' + n : '' + n; }
  function key(y, m, d) { return y + '-' + pad(m) + '-' + pad(d); }
  function daysInMonth(y, m) { return new Date(y, m, 0).getDate(); }

  function isBlocked(k) { return manual.indexOf(k) > -1 || synced.indexOf(k) > -1; }

  // --- state -------------------------------------------------------------
  var view = { y: YEAR, m: MONTH };
  var checkIn = null;
  var checkOut = null;

  function nightList(a, b) {
    var out = [];
    var cursor = new Date(a + 'T12:00:00');
    var end = new Date(b + 'T12:00:00');
    while (cursor < end) {
      out.push(key(cursor.getFullYear(), cursor.getMonth() + 1, cursor.getDate()));
      cursor.setDate(cursor.getDate() + 1);
    }
    return out;
  }

  function firstBlockedNight(a, b) {
    var nights = nightList(a, b);
    for (var i = 0; i < nights.length; i++) {
      if (isBlocked(nights[i])) return nights[i];
    }
    return null;
  }

  function pretty(k) {
    var p = k.split('-');
    return MONTHS[parseInt(p[1], 10) - 1].slice(0, 3) + ' ' + parseInt(p[2], 10) + ', ' + p[0];
  }

  // --- rendering ---------------------------------------------------------
  function render() {
    var total = daysInMonth(view.y, view.m);
    var firstDow = new Date(view.y, view.m - 1, 1).getDay();
    var todayKey = key(YEAR, MONTH, 4);

    monthLabel.textContent = MONTHS[view.m - 1] + ' ' + view.y;

    var html = '<table class="bbe-calendar" role="grid"><thead><tr>';
    DOW.forEach(function (d) { html += '<th scope="col">' + d + '</th>'; });
    html += '</tr></thead><tbody><tr>';

    for (var i = 0; i < firstDow; i++) {
      html += '<td class="bbe-cal-cell is-empty"></td>';
    }

    var col = firstDow;

    for (var d = 1; d <= total; d++) {
      var k = key(view.y, view.m, d);
      var cls = 'bbe-cal-cell';

      if (k < todayKey) cls += ' is-past';
      else if (synced.indexOf(k) > -1) cls += ' is-blocked is-synced';
      else if (manual.indexOf(k) > -1) cls += ' is-booked';
      else cls += ' is-available';

      if (checkIn && checkOut && k >= checkIn && k < checkOut) {
        cls = 'bbe-cal-cell is-range';
        if (k === checkIn) cls = 'bbe-cal-cell is-selected';
      } else if (k === checkIn) {
        cls += ' is-selected';
      }

      if (k === todayKey) cls += ' is-today';

      html += '<td class="' + cls + '" data-date="' + k + '">' +
        '<span class="bbe-day">' + d + '</span></td>';

      col++;
      if (col === 7) {
        html += '</tr>';
        col = 0;
        if (d < total) html += '<tr>';
      }
    }

    while (col > 0 && col < 7) {
      html += '<td class="bbe-cal-cell is-empty"></td>';
      col++;
    }
    html += '</tr></tbody></table>';

    body.innerHTML = html;
  }

  function refreshSummary() {
    sumIn.textContent = checkIn ? pretty(checkIn) : 'Select date';
    sumOut.textContent = checkOut ? pretty(checkOut) : 'Select date';

    if (checkIn && checkOut) {
      var nights = nightList(checkIn, checkOut).length;
      hint.hidden = true;
      form.hidden = false;
      document.querySelector('.bbe-booking-grid').classList.add('is-complete');

      if (RATE > 0) {
        totalRow.hidden = false;
        totalLabel.textContent = CURRENCY + RATE + ' × ' + nights + (nights === 1 ? ' night' : ' nights');
        totalAmount.textContent = CURRENCY + (RATE * nights).toLocaleString();
      }
    } else {
      hint.hidden = false;
      form.hidden = true;
      totalRow.hidden = true;
      document.querySelector('.bbe-booking-grid').classList.remove('is-complete');
    }

    document.getElementById('bbe-field-in').value = checkIn || '';
    document.getElementById('bbe-field-out').value = checkOut || '';
  }

  // --- selection ---------------------------------------------------------
  function pick(date) {
    result.hidden = true;

    if (isBlocked(date)) return;

    // Starting a new range.
    if (!checkIn || (checkIn && checkOut)) {
      checkIn = date;
      checkOut = null;
      render();
      refreshSummary();
      return;
    }

    // Check out on or before check-in restarts the range.
    if (date <= checkIn) {
      checkIn = date;
      checkOut = null;
      render();
      refreshSummary();
      return;
    }

    var nights = nightList(checkIn, date).length;

    if (nights < MIN_NIGHTS) {
      showResult('warn', 'The minimum stay is ' + MIN_NIGHTS + ' nights.');
      return;
    }

    var blocked = firstBlockedNight(checkIn, date);
    if (blocked) {
      showResult('error', 'Those dates are not available — ' + pretty(blocked) +
        ' is already booked. Please choose another range.');
      return;
    }

    checkOut = date;
    render();
    refreshSummary();
  }

  function showResult(kind, message) {
    result.hidden = false;
    result.className = 'bbe-result bbe-result-' + kind;
    result.textContent = message;
  }

  // --- events ------------------------------------------------------------
  body.addEventListener('click', function (e) {
    var cell = e.target.closest('.bbe-cal-cell[data-date]');
    if (!cell) return;
    pick(cell.dataset.date);
  });

  document.querySelectorAll('.bbe-cal-nav').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var dir = btn.dataset.dir === 'prev' ? -1 : 1;
      view.m += dir;
      if (view.m < 1) { view.m = 12; view.y--; }
      if (view.m > 12) { view.m = 1; view.y++; }
      render();
    });
  });

  document.getElementById('bbe-clear-dates').addEventListener('click', function () {
    checkIn = null;
    checkOut = null;
    result.hidden = true;
    render();
    refreshSummary();
  });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    form.hidden = true;
    document.getElementById('bbe-submit').disabled = true;
    showResult('success', 'Thank you! Your reservation request has been received. ' +
      'We will confirm within 24 hours. Your reference is BBE-20261204-0001.');
  });

  // --- accent switcher (preview-only chrome) ------------------------------
  var sw = document.getElementById('accent-switch');
  if (sw) {
    sw.addEventListener('click', function (e) {
      var btn = e.target.closest('button[data-accent]');
      if (!btn) return;
      sw.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', 'false'); });
      btn.setAttribute('aria-pressed', 'true');
      var hex = btn.dataset.accent;
      root.style.setProperty('--bbe-accent', hex);
      root.style.setProperty('--bbe-accent-ink', shade(hex, -0.22));
      root.style.setProperty('--bbe-accent-soft', shade(hex, 0.86));
    });
  }

  function shade(hex, amount) {
    hex = hex.replace('#', '');
    var out = '#';
    for (var i = 0; i < 3; i++) {
      var c = parseInt(hex.substr(i * 2, 2), 16);
      c = amount > 0 ? c + (255 - c) * amount : c * (1 + amount);
      var v = Math.max(0, Math.min(255, Math.round(c))).toString(16);
      out += v.length === 1 ? '0' + v : v;
    }
    return out;
  }

  // Pre-select a nice demo range so the first paint shows the filled state.
  checkIn = '2026-12-09';
  checkOut = '2026-12-13';

  render();
  refreshSummary();
})();
