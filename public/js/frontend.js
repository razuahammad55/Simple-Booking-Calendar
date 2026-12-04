/**
 * Bluebird Booking — frontend calendar.
 *
 * Selection rules (mirror of the server, which is the final authority):
 *   - a stay occupies [check-in, check-out): the check-out day itself is free
 *   - a range may never cross a night that is unavailable
 *   - if a guest picks a check-out date that would cross a blocked night, that
 *     date becomes the new check-in instead of being silently rejected
 */
(function () {
    'use strict';

    var strings = (window.bbeBooking && window.bbeBooking.i18n) || {};
    var config = (window.bbeBooking && window.bbeBooking.settings) || {};
    var ajaxUrl = (window.bbeBooking && window.bbeBooking.ajaxUrl) || '/wp-admin/admin-ajax.php';
    var nonce = (window.bbeBooking && window.bbeBooking.nonce) || '';

    function text(key, fallback) {
        return strings[key] || fallback;
    }

    function parseISO(iso) {
        var p = iso.split('-');
        return new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
    }

    function formatDate(iso) {
        var date = parseISO(iso);
        try {
            return date.toLocaleDateString(undefined, {
                month: 'short',
                day: 'numeric',
                year: 'numeric'
            });
        } catch (e) {
            return iso;
        }
    }

    function nightsBetween(a, b) {
        return Math.round((parseISO(b) - parseISO(a)) / 86400000);
    }

    /**
     * Y-m-d for `from` + n days, in local time (avoids UTC drift).
     */
    function isoAfter(from, days) {
        var date = parseISO(from);
        date.setDate(date.getDate() + days);

        var month = date.getMonth() + 1;
        var day = date.getDate();

        return date.getFullYear() + '-' + (month < 10 ? '0' + month : month) + '-' + (day < 10 ? '0' + day : day);
    }

    function money(amount, currency) {
        var rounded = Math.round(amount * 100) / 100;
        var whole = rounded % 1 === 0;
        var formatted = rounded.toLocaleString(undefined, {
            minimumFractionDigits: whole ? 0 : 2,
            maximumFractionDigits: 2
        });
        return currency + formatted;
    }

    function Booking(root) {
        this.root = root;
        this.suite = root.getAttribute('data-suite') || '';
        this.year = parseInt(root.getAttribute('data-year'), 10);
        this.month = parseInt(root.getAttribute('data-month'), 10);
        this.minNights = parseInt(root.getAttribute('data-min-nights'), 10) || 1;
        this.currency = root.getAttribute('data-currency') || '$';
        this.rate = parseFloat(root.getAttribute('data-rate')) || 0;

        this.checkIn = '';
        this.checkOut = '';
        this.busy = false;

        this.calBody = root.querySelector('#bbe-cal-body');
        this.calMonth = root.querySelector('#bbe-cal-month');
        this.loading = root.querySelector('#bbe-cal-loading');
        this.form = root.querySelector('#bbe-request-form');
        this.sumIn = root.querySelector('#bbe-sum-in');
        this.sumOut = root.querySelector('#bbe-sum-out');
        this.totalBox = root.querySelector('#bbe-summary-total');
        this.totalLabel = root.querySelector('#bbe-total-label');
        this.totalAmount = root.querySelector('#bbe-total-amount');
        this.result = root.querySelector('#bbe-result');
        this.suiteField = root.querySelector('#bbe-field-suite');
        this.clearBtn = root.querySelector('#bbe-clear-dates');
        this.submitBtn = root.querySelector('#bbe-submit');

        this.bind();
        this.refreshSummary();
    }

    Booking.prototype.bind = function () {
        var self = this;

        this.root.querySelectorAll('.bbe-cal-nav').forEach(function (btn) {
            btn.addEventListener('click', function () {
                self.changeMonth(btn.getAttribute('data-dir'));
            });
        });

        this.calBody.addEventListener('click', function (event) {
            var cell = event.target.closest('.bbe-cal-cell.is-available');
            if (cell) {
                self.pickDate(cell.getAttribute('data-date'));
            }
        });

        this.calBody.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' && event.key !== ' ') {
                return;
            }

            var cell = event.target.closest('.bbe-cal-cell.is-available');
            if (cell) {
                event.preventDefault();
                self.pickDate(cell.getAttribute('data-date'));
            }
        });

        var selector = document.querySelector('#bbe-suite-select');
        if (selector) {
            selector.addEventListener('change', function () {
                self.switchSuite(selector.value);
            });
        }

        if (this.clearBtn) {
            this.clearBtn.addEventListener('click', function () {
                self.resetSelection();
            });
        }

        if (this.form) {
            this.form.addEventListener('submit', function (event) {
                event.preventDefault();
                self.submit();
            });
        }
    };

    Booking.prototype.switchSuite = function (suite) {
        if (!suite) {
            return;
        }

        this.suite = suite;
        this.resetSelection();

        if (this.suiteField) {
            this.suiteField.value = suite;
        }

        this.loadMonth();
    };

    Booking.prototype.changeMonth = function (direction) {
        if (this.loading && !this.loading.hidden) {
            return;
        }

        this.month += direction === 'next' ? 1 : -1;

        if (this.month > 12) {
            this.month = 1;
            this.year += 1;
        } else if (this.month < 1) {
            this.month = 12;
            this.year -= 1;
        }

        this.loadMonth();
    };

    Booking.prototype.loadMonth = function () {
        var self = this;

        if (!this.suite) {
            return;
        }

        if (this.loading) {
            this.loading.hidden = false;
        }

        var body = new URLSearchParams();
        body.append('action', 'bbe_get_calendar');
        body.append('nonce', nonce);
        body.append('suite', this.suite);
        body.append('year', this.year);
        body.append('month', this.month);

        fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.success && res.data) {
                    self.calBody.innerHTML = res.data.html;
                    self.calMonth.textContent = res.data.title;
                    self.year = res.data.year;
                    self.month = res.data.month;
                    self.paintSelection();
                }
            })
            .catch(function () {
                self.showResult('error', text('error', 'Something went wrong. Please refresh and try again.'));
            })
            .finally(function () {
                if (self.loading) {
                    self.loading.hidden = true;
                }
            });
    };

    /**
     * Availability of a single night, read from the rendered month.
     *
     * Returns 'available', 'unavailable', or 'unknown' when the date falls in
     * a month that is not rendered yet. Unknown is never treated as blocked —
     * the server check that follows is authoritative for those dates.
     */
    Booking.prototype.nightState = function (date) {
        var cell = this.calBody.querySelector('.bbe-cal-cell[data-date="' + date + '"]');

        if (!cell || cell.classList.contains('is-empty')) {
            return 'unknown';
        }

        return cell.classList.contains('is-available') ? 'available' : 'unavailable';
    };

    Booking.prototype.isAvailable = function (date) {
        return this.nightState(date) === 'available';
    };

    /**
     * First unavailable night in [from, to), or '' when the range is clear.
     */
    Booking.prototype.firstBlockedNight = function (from, to) {
        var nights = nightsBetween(from, to);

        for (var i = 0; i < nights; i++) {
            var iso = isoAfter(from, i);

            if (this.nightState(iso) === 'unavailable') {
                return iso;
            }
        }

        return '';
    };

    /**
     * The furthest possible check-out after a given check-in: the first
     * unavailable night, or the end of the rendered months.
     */
    Booking.prototype.maxCheckout = function (from) {
        for (var i = 1; i <= 92; i++) {
            var iso = isoAfter(from, i);

            if (this.nightState(iso) === 'unavailable') {
                return iso;
            }

            if (this.nightState(iso) === 'unknown') {
                return '';
            }
        }

        return '';
    };

    Booking.prototype.pickDate = function (date) {
        if (this.busy) {
            return;
        }

        this.clearResult();

        // No check-in yet, or a complete range: start over.
        if (!this.checkIn || (this.checkIn && this.checkOut)) {
            this.startSelection(date);
            return;
        }

        // Clicking on or before the check-in restarts from there.
        if (date <= this.checkIn) {
            this.startSelection(date);
            return;
        }

        var nights = nightsBetween(this.checkIn, date);

        if (nights < this.minNights) {
            this.showResult('warn', text('minStay', 'That stay is shorter than the minimum.'));
            return;
        }

        // The requested range crosses an unavailable night. Per the agreed
        // behaviour the clicked date becomes the new check-in and we wait for
        // the guest to choose their check-out.
        var blocked = this.firstBlockedNight(this.checkIn, date);

        if (blocked) {
            this.startSelection(date);
            this.showResult('warn', text('rangeBlocked', 'Those dates include a night that is already booked, so we moved your check-in to the date you picked. Please choose a new check-out date.'));
            return;
        }

        this.confirmRange(date);
    };

    Booking.prototype.startSelection = function (date) {
        this.checkIn = date;
        this.checkOut = '';
        this.paintSelection();
        this.refreshSummary();
    };

    /**
     * Ask the server before accepting the range. The server is the authority;
     * if it disagrees we fall back to restarting the selection.
     */
    Booking.prototype.confirmRange = function (date) {
        var self = this;
        var body = new URLSearchParams();

        body.append('action', 'bbe_check_availability');
        body.append('nonce', nonce);
        body.append('suite', this.suite);
        body.append('check_in', this.checkIn);
        body.append('check_out', date);

        this.busy = true;

        fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.success) {
                    self.checkOut = date;
                    self.paintSelection();
                    self.refreshSummary();
                    return;
                }

                self.startSelection(date);
                self.showResult('warn', (res && res.data && res.data.message) || text('unavailable', 'Those dates are not available.'));
            })
            .catch(function () {
                // A failed pre-check must not strand the guest: the submit
                // endpoint validates authoritatively anyway.
                self.checkOut = date;
                self.paintSelection();
                self.refreshSummary();
            })
            .finally(function () {
                self.busy = false;
            });
    };

    Booking.prototype.resetSelection = function () {
        this.checkIn = '';
        this.checkOut = '';
        this.clearResult();
        this.paintSelection();
        this.refreshSummary();
    };

    Booking.prototype.paintSelection = function () {
        var self = this;
        var limit = '';

        if (this.checkIn && !this.checkOut) {
            limit = this.maxCheckout(this.checkIn);
        }

        this.calBody.querySelectorAll('.bbe-cal-cell[data-date]').forEach(function (cell) {
            cell.classList.remove('is-selected', 'is-range');

            var date = cell.getAttribute('data-date');

            if (date === self.checkIn || (self.checkOut && date === self.checkOut)) {
                cell.classList.add('is-selected');
                return;
            }

            if (!self.checkIn) {
                return;
            }

            // Preview the reachable stretch from the check-in: it ends at the
            // first unavailable night, so the guest sees how far they can go.
            if (!self.checkOut && date > self.checkIn && (!limit || date < limit) && cell.classList.contains('is-available')) {
                cell.classList.add('is-range');
                return;
            }

            if (self.checkOut && date > self.checkIn && date < self.checkOut) {
                cell.classList.add('is-range');
            }
        });
    };

    Booking.prototype.refreshSummary = function () {
        var emptyLabel = text('selectDate', 'Select date');

        if (this.sumIn) {
            this.sumIn.textContent = this.checkIn ? formatDate(this.checkIn) : emptyLabel;
        }

        if (this.sumOut) {
            this.sumOut.textContent = this.checkOut ? formatDate(this.checkOut) : emptyLabel;
        }

        var complete = !!(this.checkIn && this.checkOut);

        if (this.totalBox) {
            if (complete && this.rate > 0) {
                var nights = nightsBetween(this.checkIn, this.checkOut);
                this.totalBox.hidden = false;

                if (this.totalLabel) {
                    this.totalLabel.textContent = money(this.rate, this.currency) + ' × ' +
                        nights + ' ' + (nights === 1 ? text('night', 'night') : text('nights', 'nights'));
                }

                if (this.totalAmount) {
                    this.totalAmount.textContent = money(this.rate * nights, this.currency);
                }
            } else {
                this.totalBox.hidden = true;
            }
        }

        if (this.form) {
            this.form.querySelector('#bbe-field-in').value = this.checkIn;
            this.form.querySelector('#bbe-field-out').value = this.checkOut;
        }

        if (this.submitBtn) {
            this.submitBtn.disabled = !complete;
        }
    };

    Booking.prototype.clearResult = function () {
        if (this.result) {
            this.result.hidden = true;
            this.result.innerHTML = '';
        }
    };

    Booking.prototype.showResult = function (type, message) {
        if (!this.result) {
            return;
        }

        this.result.hidden = false;
        this.result.className = 'bbe-result bbe-result-' + type;
        this.result.textContent = message;
    };

    Booking.prototype.submit = function () {
        var self = this;

        if (!this.checkIn || !this.checkOut || this.busy) {
            return;
        }

        var button = this.submitBtn;
        var original = button ? button.innerHTML : '';

        var data = new FormData(this.form);
        data.append('action', 'bbe_submit_booking');
        data.append('nonce', nonce);
        data.append('suite', this.suite);
        data.append('check_in', this.checkIn);
        data.append('check_out', this.checkOut);

        this.busy = true;

        if (button) {
            button.disabled = true;
            button.innerHTML = '<span class="bbe-spinner"></span> ' + text('submitting', 'Sending…');
        }

        fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: data
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.success) {
                    self.form.hidden = true;
                    self.showResult('success', (res.data && res.data.message) ? res.data.message : text('requestSent', 'Request sent'));
                    self.resetSelection();
                    self.loadMonth();
                    return;
                }

                self.showResult('error', (res && res.data && res.data.message) ? res.data.message : text('error', 'Something went wrong.'));
            })
            .catch(function () {
                self.showResult('error', text('error', 'Something went wrong. Please try again.'));
            })
            .finally(function () {
                self.busy = false;
                if (button) {
                    button.disabled = false;
                    button.innerHTML = original;
                }
                self.refreshSummary();
            });
    };

    function init() {
        document.querySelectorAll('.bbe-booking').forEach(function (root) {
            if (root.dataset.bbeReady) {
                return;
            }

            root.dataset.bbeReady = '1';
            new Booking(root);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
