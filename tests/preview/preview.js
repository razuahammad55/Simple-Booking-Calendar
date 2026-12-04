// Renders a December 2026 grid that mimics calendar-month.php output.
(function () {
  var body = document.getElementById('demo-cal');
  if (!body) return;

  var firstDow = 2;      // 1 Dec 2026 is a Tuesday
  var days = 31;
  var today = 3;

  var booked = [24, 25, 26, 27, 28];
  var blocked = [5, 6];
  var past = [1, 2];
  var selected = [10, 11, 12, 13, 14];

  function cell(cls, inner, date) {
    return '<td class="' + cls + '" data-date="' + date + '">' + inner + '</td>';
  }

  var html = '<table class="bbe-calendar" role="grid"><thead><tr>';
  ['S','M','T','W','T','F','S'].forEach(function (d) {
    html += '<th scope="col">' + d + '</th>';
  });
  html += '</tr></thead><tbody><tr>';

  for (var i = 0; i < firstDow; i++) {
    html += '<td class="bbe-cal-cell is-empty"></td>';
  }

  var col = firstDow;
  for (var d = 1; d <= days; d++) {
    var cls = 'bbe-cal-cell';
    if (past.indexOf(d) > -1) cls += ' is-past';
    else if (booked.indexOf(d) > -1) cls += ' is-booked';
    else if (blocked.indexOf(d) > -1) cls += ' is-blocked';
    else cls += ' is-available';

    if (selected.indexOf(d) > -1) {
      cls = 'bbe-cal-cell is-selected';
      if (d > 10 && d < 14) cls = 'bbe-cal-cell is-range';
    }
    if (d === today) cls += ' is-today';

    html += cell(cls, '<span class="bbe-day">' + d + '</span>', '2026-12-' + (d < 10 ? '0' + d : d));

    col++;
    if (col === 7) {
      html += '</tr>';
      col = 0;
      if (d < days) html += '<tr>';
    }
  }

  while (col > 0 && col < 7) {
    html += '<td class="bbe-cal-cell is-empty"></td>';
    col++;
  }
  html += '</tr></tbody></table>';

  body.innerHTML = html;

  document.getElementById('demo-form').addEventListener('submit', function (e) {
    e.preventDefault();
    var pane = document.querySelector('.bbe-form-pane');
    pane.innerHTML = '<div class="bbe-result bbe-result-success">Thank you! Your reservation request has been submitted. Your booking reference is <strong>BBE-20261203-0001</strong>.</div>';
  });
})();
