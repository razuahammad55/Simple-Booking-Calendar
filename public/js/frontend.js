/**
 * Bluebird Booking — frontend calendar.
 *
 * No dependencies. Handles month navigation, range selection, and the
 * reservation request form.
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

    function formatDate(iso) {
        var parts = iso.split('-');
        var date = new Date(parts[0], parseInt(parts[1], 10) - 1, parts[2]);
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
        var start = new Date(a + 'T00:00:00');
        var end = new Date(b + 'T00:00:00');
        return Math.round((end - start) / 86400000);
    }

    function addDays(iso, days) {
        var date = new Date(iso + 'T00:00:00');
        date.setDate(date.getDate() + days);
        return date.toISOString().slice(0, 10);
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
        this.selectingOut = false;
        this.serverApproved = true;

        this.calBody = root.querySelector('#bbe-cal-body');
        this.calMonth = root.querySelector('#bbe-cal-month');
        this.loading = root.querySelector('#bbe-cal-loading');
        this.form = root.querySelector('#bbe-request-form');
        this.hint = root.querySelector('#bbe-hint');
        this.sumIn = root.querySelector('#bbe-sum-in');
        this.sumOut = root.querySelector('#bbe-sum-out');
        this.sumNights = root.querySelector('#bbe-sum-nights');
        this.result = root.querySelector('#bbe-result');
        this.suiteField = root.querySelector('#bbe-field-suite');
        this.totalBox = root.querySelector('#bbe-summary-total');
        this.totalLabel = root.querySelector('#bbe-total-label');
        this.totalAmount = root.querySelector('#bbe-total-amount');
        this.clearBtn = root.querySelector('#bbe-clear-dates');

        this.bind();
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
        this.checkIn = '';
        this.checkOut = '';
        this.selectingOut = false;
        this.serverApproved = true;
        if (this.suiteField) {
            this.suiteField.value = suite;
        }
        this.renderSelection();
        this.loadMonth();
    };

    Booking.prototype.changeMonth = function (direction) {
        if (this.loading && !this.loading.hidden) {
            return;
        }

        if (direction === 'next') {
            this.month += 1;
        } else {
            this.month -= 1;
        }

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

    Booking.prototype.pickDate = function (date) {
        if (!this.selectingOut || !this.checkIn) {
            this.selectIn(date);
            return;
        }

        // Clicking on or before the check-in restarts the selection.
        if (date <= this.checkIn) {
            this.selectIn(date);
            return;
        }

        var nights = nightsBetween(this.checkIn, date);

        if (nights < this.minNights) {
            this.showResult('warn', text('minStay', 'That stay is shorter than the minimum.'));
            return;
        }

        // The nights actually occupied are [checkIn, checkOut). A stay may end
        // on the day another begins (same-day turnover), but it may never span
        // a night that is already taken.
        var blockedNight = this.firstBlockedNight(this.checkIn, date);

        if (blockedNight) {
            this.showResult(
                'warn',
                text('rangeBlocked', 'Those dates are not available — the stay cannot cross a night that is already booked. Please choose different dates.')
            );
            return;
        }

        this.checkOut = date;
        this.selectingOut = false;
        this.paintSelection();
        this.refreshSummary();
    };

    /**
     * Forget the current selection entirely.
     */
    Booking.prototype.resetSelection = function () {
        this.checkIn = '';
        this.checkOut = '';
        this.selectingOut = false;
        this.serverApproved = true;
        this.clearResult();
        this.paintSelection();
        this.renderSelection();
        this.setHint(text('selectCheckin', 'Choose your check-in date on the calendar.'));
    };

    /**
     * Start a new selection at the given date.
     */
    Booking.prototype.selectIn = function (date) {
        this.checkIn = date;
        this.checkOut = '';
        this.selectingOut = true;
        this.clearResult();
        this.setHint(text('selectCheckout', 'Now select your check-out date.'));
        this.paintSelection();
        this.refreshSummary();
    };

    /**
     * Return the first unavailable night inside [from, to), or null.
     *
     * Uses the rendered calendar: a cell is "bookable as check-in" only when it
     * carries .is-available, so any other state inside the span is a conflict.
     */
    Booking.prototype.firstBlockedNight = function (from, to) {
        var cells = this.calBody.querySelectorAll('.bbe-cal-cell[data-date]');
        var blocked = null;
        var self = this;

        cells.forEach(function (cell) {
            var date = cell.getAttribute('data-date');

            if (date <= from || date >= to) {
                return;
            }

            var unavailable = !cell.classList.contains('is-available');

            if (unavailable && !blocked) {
                blocked = date;
            }
        });

        return blocked;
    };

    /**
     * Query the server for the definitive answer before showing the form.
     */
    Booking.prototype.refreshSummary = function () {
        var self = this;

        if (!this.checkIn || !this.checkOut) {
            return;
        }

        var body = new URLSearchParams();
        body.append('action', 'bbe_check_availability');
        body.append('nonce', nonce);
        body.append('suite', this.suite);
        body.append('check_in', this.checkIn);
        body.append('check_out', this.checkOut);

        fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.success) {
                    self.serverApproved = true;
                    return;
                }

                self.serverApproved = false;
                self.checkOut = '';
                self.selectingOut = true;
                self.paintSelection();
                self.showResult('warn', (res && res.data && res.data.message) || text('unavailable', 'Those dates are not available.'));
            })
            .catch(function () {
                // Never block the UI on a failed pre-check; the submit endpoint
                // re-validates authoritatively.
                self.serverApproved = true;
            });
    };

    /**
     * Clear any visible message.
     */
    Booking.prototype.clearResult = function () {
        if (this.result) {
            this.result.hidden = true;
            this.result.innerHTML = '';
        }
    };

    Booking.prototype.paintSelection = function () {
        var self = this;
        var cells = this.calBody.querySelectorAll('.bbe-cal-cell');

        cells.forEach(function (cell) {
            cell.classList.remove('is-selected', 'is-range', 'is-range-end', 'is-range-start');
            var date = cell.getAttribute('data-date');
            if (!date) {
                return;
            }

            if (date === self.checkIn) {
                cell.classList.add('is-selected', 'is-range-start');
            } else if (self.checkOut && date === self.checkOut) {
                cell.classList.add('is-selected', 'is-range-end');
            } else if (self.checkIn && !self.checkOut && date > self.checkIn && cell.classList.contains('is-available')) {
                cell.classList.add('is-range');
            } else if (self.checkIn && self.checkOut && date > self.checkIn && date < self.checkOut) {
                cell.classList.add('is-range');
            }
        });

        this.renderSelection();
    };

    Booking.prototype.renderSelection = function () {
        if (this.sumIn) {
            this.sumIn.textContent = this.checkIn ? formatDate(this.checkIn) : text('selectCheckin', 'Select date');
        }
        if (this.sumOut) {
            this.sumOut.textContent = (this.checkOut || (this.selectingOut && this.checkIn))
                ? (this.checkOut ? formatDate(this.checkOut) : '—')
                : text('selectCheckin', 'Select date');
        }

        if (this.sumNights) {
            if (this.checkIn && this.checkOut) {
                var n = nightsBetween(this.checkIn, this.checkOut);
                this.sumNights.textContent = n + ' ' + (n === 1 ? text('night', 'night') : text('nights', 'nights'));
            } else {
                this.sumNights.textContent = '';
            }
        }

        // Price breakdown: "$245 × 3 nights            $735"
        if (this.totalBox) {
            if (this.checkIn && this.checkOut) {
                var nights = nightsBetween(this.checkIn, this.checkOut);
                var total = nights * this.rate;

                this.totalBox.hidden = false;

                if (this.totalLabel) {
                    this.totalLabel.textContent = this.rate > 0
                        ? this.currency + this.rate + ' × ' + nights + ' ' + (nights === 1 ? text('night', 'night') : text('nights', 'nights'))
                        : nights + ' ' + (nights === 1 ? text('night', 'night') : text('nights', 'nights'));
                }

                if (this.totalAmount) {
                    this.totalAmount.textContent = this.rate > 0
                        ? this.currency + total.toLocaleString()
                        : '';
                }
            } else {
                this.totalBox.hidden = true;
                if (this.totalLabel) { this.totalLabel.textContent = ''; }
                if (this.totalAmount) { this.totalAmount.textContent = ''; }
            }
        }

        if (this.form) {
            var ready = this.checkIn && this.checkOut && this.serverApproved;
            this.form.hidden = !ready;
            if (ready) {
                this.form.querySelector('#bbe-field-in').value = this.checkIn;
                this.form.querySelector('#bbe-field-out').value = this.checkOut;
                if (this.hint) {
                    this.hint.hidden = true;
                }
            }
        }

        if (!this.checkIn) {
            this.setHint(text('selectCheckin', 'Choose your check-in date on the calendar.'));
        }
    };

    Booking.prototype.setHint = function (message) {
        if (this.hint) {
            this.hint.hidden = false;
            this.hint.textContent = message;
        }
    };

    Booking.prototype.showResult = function (type, message) {
        if (!this.result) {
            return;
        }
        this.result.hidden = false;
        this.result.className = 'bbe-result bbe-result-' + type;
        this.result.innerHTML = message;
    };

    Booking.prototype.submit = function () {
        var self = this;
        var button = this.form.querySelector('.bbe-submit');

        if (!this.checkIn || !this.checkOut) {
            return;
        }

        var data = new FormData(this.form);
        data.append('action', 'bbe_submit_booking');
        data.append('nonce', nonce);
        data.append('suite', this.suite);
        data.append('check_in', this.checkIn);
        data.append('check_out', this.checkOut);

        var original = button ? button.innerHTML : '';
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
                    self.root.querySelector('.bbe-booking-grid').classList.add('is-complete');
                    self.showResult('success', (res.data && res.data.message) ? res.data.message : text('requestSent', 'Request sent.'));
                    self.result.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    self.loadMonth();
                } else {
                    var message = (res && res.data && res.data.message) ? res.data.message : text('error', 'Something went wrong.');
                    self.showResult('error', message);
                }
            })
            .catch(function () {
                self.showResult('error', text('error', 'Something went wrong. Please try again.'));
            })
            .finally(function () {
                if (button) {
                    button.disabled = false;
                    button.innerHTML = original;
                }
            });
    };

    function init() {
        document.querySelectorAll('.bbe-booking').forEach(function (root) {
            if (root.dataset.bbeReady) {
                return;
            }
            root.dataset.bbeReady = '1';

            var instance = new Booking(root);

            // If the page already rendered a month, paint initial state.
            if (instance.calBody.querySelector('.bbe-calendar')) {
                instance.renderSelection();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
