/*
 * Design preview behaviour.
 *
 * Mirrors public/js/frontend.js:
 *   - a stay occupies [check-in, check-out), so the check-out day is free
 *   - a range may never cross an unavailable night
 *   - picking a check-out that would cross one makes that date the new
 *     check-in, exactly like the live widget
 *   - total = nights x the suite's nightly rate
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
  var form = document.getElementById('bbe-request-form');
  var submitBtn = document.getElementById('bbe-submit');
  var result = document.getElementById('bbe-result');

  var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
    'August', 'September', 'October', 'November', 'December'];
  var DOW = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

  // Faked availability: two synced nights and one owner block.
  var synced = ['2026-12-18', '2026-12-19', '2026-12-20'];
  var manual = ['2026-12-05', '2026-12-06'];

  function pad(n) { return n < 10 ? '0' + n : '' + n; }
  function key(y, m, d) { return y + '-' + pad(m) + '-' + pad(d); }
  function daysInMonth(y, m) { return new Date(y, m, 0).getDate(); }

  function parseISO(iso) {
    var p = iso.split('-');
    return new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
  }

  function isoAfter(from, days) {
    var d = parseISO(from);
    d.setDate(d.getDate() + days);
    return key(d.getFullYear(), d.getMonth() + 1, d.getDate());
  }

  function isUnavailable(k) {
    return synced.indexOf(k) > -1 || manual.indexOf(k) > -1;
  }

  var view = { y: YEAR, m: MONTH };
  var checkIn = '';
  var checkOut = '';

  function nightsBetween(a, b) {
    return Math.round((parseISO(b) - parseISO(a)) / 86400000);
  }

  function pretty(k) {
    var p = k.split('-');
    return MONTHS[parseInt(p[1], 10) - 1].slice(0, 3) + ' ' + parseInt(p[2], 10) + ', ' + p[0];
  }

  function money(amount) {
    return CURRENCY + Math.round(amount).toLocaleString();
  }

  function maxCheckout(from) {
    for (var i = 1; i <= 62; i++) {
      var k = isoAfter(from, i);
      if (isUnavailable(k)) return k;
    }
    return '';
  }

  function render() {
    var total = daysInMonth(view.y, view.m);
    var firstDow = new Date(view.y, view.m - 1, 1).getDay();
    var todayKey = key(YEAR, MONTH, 4);
    var limit = checkIn && !checkOut ? maxCheckout(checkIn) : '';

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
      var available = false;

      if (k < todayKey) cls += ' is-past';
      else if (synced.indexOf(k) > -1) cls += ' is-blocked is-synced';
      else if (manual.indexOf(k) > -1) cls += ' is-booked';
      else { cls += ' is-available'; available = true; }

      if (k === checkIn || (checkOut && k === checkOut)) {
        cls = 'bbe-cal-cell is-selected';
      } else if (available && checkIn && k > checkIn && !checkOut && (!limit || k < limit)) {
        cls = 'bbe-cal-cell is-range';
      } else if (available && checkIn && checkOut && k > checkIn && k < checkOut) {
        cls = 'bbe-cal-cell is-range';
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
    var emptyLabel = 'Select date';

    sumIn.textContent = checkIn ? pretty(checkIn) : emptyLabel;
    sumOut.textContent = checkOut ? pretty(checkOut) : emptyLabel;

    if (checkIn && checkOut && RATE > 0) {
      var nights = nightsBetween(checkIn, checkOut);
      totalRow.hidden = false;
      totalLabel.textContent = money(RATE) + ' × ' + nights + (nights === 1 ? ' night' : ' nights');
      totalAmount.textContent = money(RATE * nights);
    } else {
      totalRow.hidden = true;
    }

    document.getElementById('bbe-field-in').value = checkIn;
    document.getElementById('bbe-field-out').value = checkOut;
    submitBtn.disabled = !(checkIn && checkOut);
  }

  function startSelection(k) {
    checkIn = k;
    checkOut = '';
    render();
    refreshSummary();
  }

  function showResult(kind, message) {
    result.hidden = false;
    result.className = 'bbe-result bbe-result-' + kind;
    result.textContent = message;
  }

  function pick(k) {
    result.hidden = true;

    if (!checkIn || (checkIn && checkOut)) {
      startSelection(k);
      return;
    }

    if (k <= checkIn) {
      startSelection(k);
      return;
    }

    if (nightsBetween(checkIn, k) < MIN_NIGHTS) {
      showResult('warn', 'That stay is shorter than the ' + MIN_NIGHTS + '-night minimum.');
      return;
    }

    for (var i = 0; i < nightsBetween(checkIn, k); i++) {
      if (isUnavailable(isoAfter(checkIn, i))) {
        startSelection(k);
        showResult('warn', 'Those dates include a night that is already booked, so we moved your check-in to ' +
          pretty(k) + '. Please choose a new check-out date.');
        return;
      }
    }

    checkOut = k;
    render();
    refreshSummary();
  }

  body.addEventListener('click', function (e) {
    var cell = e.target.closest('.bbe-cal-cell.is-available');
    if (cell) pick(cell.dataset.date);
  });

  document.querySelectorAll('.bbe-cal-nav').forEach(function (btn) {
    btn.addEventListener('click', function () {
      view.m += btn.dataset.dir === 'prev' ? -1 : 1;
      if (view.m < 1) { view.m = 12; view.y--; }
      if (view.m > 12) { view.m = 1; view.y++; }
      render();
    });
  });

  document.getElementById('bbe-clear-dates').addEventListener('click', function () {
    result.hidden = true;
    startSelection('');
    render();
    refreshSummary();
  });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    form.hidden = true;
    showResult('success', 'Thank you! Your reservation request has been received. ' +
      'We will confirm within 24 hours. Your reference is BBE-20261204-0001.');
  });

  // Start with a demo range so the first paint shows the designed state.
  checkIn = '2026-12-15';
  checkOut = '2026-12-17';

  render();
  refreshSummary();
})();
