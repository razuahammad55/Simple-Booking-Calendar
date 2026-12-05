/**
 * Bluebird Booking — frontend calendar.
 *
 * Performance rules that this file follows:
 *   - one network request is in flight at a time; superseded months are aborted
 *   - the calendar HTML is cached per month, so paging back and forth is instant
 *   - selection is computed from the current month's nodes only, never the DOM
 *     at large, and never with a per-day querySelector
 *   - nothing is recalculated on hover or mousemove
 *
 * Booking rules:
 *   - a stay occupies [check-in, check-out), so the check-out day stays free
 *   - a range may never cross a night that is unavailable
 *   - a check-out that would cross one becomes the new check-in
 */
(function () {
    'use strict';

    var strings = (window.bbeBooking && window.bbeBooking.i18n) || {};
    var ajaxUrl = (window.bbeBooking && window.bbeBooking.ajaxUrl) || '/wp-admin/admin-ajax.php';
    var nonce = (window.bbeBooking && window.bbeBooking.nonce) || '';

    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
        'August', 'September', 'October', 'November', 'December'];

    function text(key, fallback) {
        return strings[key] || fallback;
    }

    /* ---------------------------------------------------------------- dates */

    // Y-m-d <-> integer day numbers. Comparing integers is far cheaper than
    // allocating Date objects, and avoids every timezone trap.
    function toDay(iso) {
        var p = iso.split('-');
        return Date.UTC(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10)) / 86400000;
    }

    function fromDay(day) {
        var d = new Date(day * 86400000);
        return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate());
    }

    function pad(n) {
        return n < 10 ? '0' + n : '' + n;
    }

    function formatDate(iso) {
        var p = iso.split('-');
        return MONTHS[parseInt(p[1], 10) - 1].slice(0, 3) + ' ' + parseInt(p[2], 10) + ', ' + p[0];
    }

    function money(amount, currency) {
        var rounded = Math.round(amount * 100) / 100;
        var whole = rounded % 1 === 0;
        return currency + rounded.toLocaleString(undefined, {
            minimumFractionDigits: whole ? 0 : 2,
            maximumFractionDigits: 2
        });
    }

    /* --------------------------------------------------------------- widget */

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

        // Availability of the rendered month: day number -> true/false.
        // The whole selection logic reads this map, never the DOM.
        this.days = {};
        this.months = {};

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
        this.calResult = root.querySelector('#bbe-cal-result');
        this.suiteField = root.querySelector('#bbe-field-suite');
        this.clearBtn = root.querySelector('#bbe-clear-dates');
        this.submitBtn = root.querySelector('#bbe-submit');
        this.fieldIn = root.querySelector('#bbe-field-in');
        this.fieldOut = root.querySelector('#bbe-field-out');

        this.bind();
        this.indexMonth();
        this.refreshSummary();
    }

    Booking.prototype.bind = function () {
        var self = this;

        this.root.querySelectorAll('.bbe-cal-nav').forEach(function (btn) {
            btn.addEventListener('click', function () {
                self.changeMonth(btn.getAttribute('data-dir'));
            });
        });

        // One delegated listener; no per-cell handlers.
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

    /**
     * Read the rendered month once and cache which days are bookable.
     * A single pass replaces every later DOM query.
     */
    Booking.prototype.indexMonth = function () {
        var self = this;
        this.days = {};

        this.calBody.querySelectorAll('.bbe-cal-cell[data-date]').forEach(function (cell) {
            self.days[toDay(cell.getAttribute('data-date'))] = cell.classList.contains('is-available');
        });
    };

    Booking.prototype.isFree = function (day) {
        return this.days[day] === true;
    };

    /**
     * Is every night in [from, to) free? Returns the first blocked day, or 0.
     */
    Booking.prototype.firstBlocked = function (from, to) {
        for (var day = from; day < to; day++) {
            if (!this.isFree(day)) {
                return day;
            }
        }

        return 0;
    };

    /**
     * How far a check-out may go: the first unavailable night, or 0 when the
     * edge of the rendered month is reached (unknown is not "blocked").
     */
    Booking.prototype.limit = function (from) {
        for (var day = from + 1; day <= from + 92; day++) {
            if (this.days[day] === false) {
                return day;
            }
            if (this.days[day] === undefined) {
                return 0;
            }
        }

        return 0;
    };

    Booking.prototype.switchSuite = function (suite) {
        if (!suite) {
            return;
        }

        this.suite = suite;
        this.months = {};
        this.resetSelection();

        if (this.suiteField) {
            this.suiteField.value = suite;
        }

        this.loadMonth(true);
    };

    Booking.prototype.changeMonth = function (direction) {
        var year = this.year;
        var month = this.month + (direction === 'next' ? 1 : -1);

        if (month > 12) {
            month = 1;
            year += 1;
        } else if (month < 1) {
            month = 12;
            year -= 1;
        }

        this.loadMonth(false, year, month);
    };

    /**
     * Fetch a month. Cached months render with no network at all.
     */
    Booking.prototype.loadMonth = function (force, year, month) {
        var self = this;
        var y = year || this.year;
        var m = month || this.month;
        var key = y + '-' + m;

        if (!this.suite) {
            return;
        }

        if (!force && this.months[key]) {
            this.renderMonth(this.months[key]);
            return;
        }

        if (this.loading) {
            this.loading.hidden = false;
        }

        // Abort a request that is still running: only the newest month matters.
        if (this.pending && this.pending.abort) {
            this.pending.abort();
        }

        var body = new URLSearchParams();
        body.append('action', 'bbe_get_calendar');
        body.append('nonce', nonce);
        body.append('suite', this.suite);
        body.append('year', y);
        body.append('month', m);

        var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        this.pending = controller;

        fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString(),
            signal: controller ? controller.signal : undefined
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.success || !res.data) {
                    return;
                }

                self.months[res.data.year + '-' + res.data.month] = res.data;
                self.renderMonth(res.data);
            })
            .catch(function (error) {
                if (error && error.name === 'AbortError') {
                    return;
                }
                self.showResult('error', text('error', 'Something went wrong. Please refresh and try again.'));
            })
            .finally(function () {
                if (self.loading) {
                    self.loading.hidden = true;
                }
                if (self.pending === controller) {
                    self.pending = null;
                }
            });
    };

    Booking.prototype.renderMonth = function (data) {
        if (this.calResult) {
            this.calResult.hidden = true;
        }

        this.calBody.innerHTML = data.html;
        this.calMonth.textContent = data.title;
        this.year = data.year;
        this.month = data.month;

        if (typeof data.rate === 'number') {
            this.rate = data.rate;
        }

        this.indexMonth();
        this.paintSelection();
    };

    /* ----------------------------------------------------------- selection */

    Booking.prototype.pickDate = function (date) {
        if (this.busy) {
            return;
        }

        var day = toDay(date);
        this.clearResult();

        if (!this.checkIn || (this.checkIn && this.checkOut)) {
            this.startSelection(date);
            return;
        }

        var start = toDay(this.checkIn);

        if (day <= start) {
            this.startSelection(date);
            return;
        }

        var nights = day - start;

        if (nights < this.minNights) {
            // Keep the guest on the calendar with a visible explanation
            // instead of dropping the range and saying nothing.
            this.showResult('warn', this.minStayMessage());
            return;
        }

        var blocked = this.firstBlocked(start, day);

        if (blocked) {
            this.startSelection(date);
            this.showResult('warn', text('rangeBlocked', 'Those dates include a night that is already booked, so we moved your check-in to the date you picked. Please choose a new check-out date.'));
            return;
        }

        this.confirmRange(date);
    };

    Booking.prototype.minStayMessage = function () {
        if (this.minNights === 1) {
            return text('minStay1', 'Please choose at least one night.');
        }

        return text('minStay', 'The minimum stay is %d nights.').replace('%d', this.minNights);
    };

    Booking.prototype.startSelection = function (date) {
        this.checkIn = date;
        this.checkOut = '';
        this.paintSelection();
        this.refreshSummary();
    };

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

                self.showResult('warn', (res && res.data && res.data.message) || text('unavailable', 'Those dates are not available.'));
            })
            .catch(function () {
                // A failed pre-check must not strand the guest; submit
                // validates authoritatively.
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

    /**
     * Repaint selection classes. Only touches cells that carry a state
     * change, so a repaint is a cheap loop over one month.
     */
    Booking.prototype.paintSelection = function () {
        var start = this.checkIn ? toDay(this.checkIn) : 0;
        var end = this.checkOut ? toDay(this.checkOut) : 0;
        var limit = this.checkIn && !this.checkOut ? this.limit(start) : 0;

        this.calBody.querySelectorAll('.bbe-cal-cell[data-date]').forEach(function (cell) {
            var day = toDay(cell.getAttribute('data-date'));
            var shouldSelect = day === start || (end && day === end);
            var shouldRange = false;

            if (!shouldSelect && start) {
                if (!end) {
                    shouldRange = day > start && (!limit || day < limit) && cell.classList.contains('is-available');
                } else {
                    shouldRange = day > start && day < end;
                }
            }

            cell.classList.toggle('is-selected', shouldSelect);
            cell.classList.toggle('is-range', shouldRange);
        });
    };

    /* ------------------------------------------------------------- summary */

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
                var nights = toDay(this.checkOut) - toDay(this.checkIn);
                this.totalBox.hidden = false;

                if (this.totalLabel) {
                    this.totalLabel.textContent = money(this.rate, this.currency) + ' × ' + nights + ' ' +
                        (nights === 1 ? text('night', 'night') : text('nights', 'nights'));
                }

                if (this.totalAmount) {
                    this.totalAmount.textContent = money(this.rate * nights, this.currency);
                }
            } else {
                this.totalBox.hidden = true;
            }
        }

        if (this.fieldIn) {
            this.fieldIn.value = this.checkIn;
        }

        if (this.fieldOut) {
            this.fieldOut.value = this.checkOut;
        }

        if (this.submitBtn) {
            this.submitBtn.disabled = !complete;
        }
    };

    /* ------------------------------------------------------------ messages */

    Booking.prototype.clearResult = function () {
        [this.result, this.calResult].forEach(function (node) {
            if (node) {
                node.hidden = true;
                node.textContent = '';
            }
        });
    };

    /**
     * Show a message.
     *
     * Date-selection problems appear directly under the calendar header, so a
     * guest never has to scroll past the form to find out what went wrong.
     *
     * @param {string} type    success | error | warn
     * @param {string} message
     * @param {boolean} inForm Force the message into the form panel.
     */
    Booking.prototype.showResult = function (type, message, inForm) {
        var node = inForm ? this.result : (this.calResult || this.result);

        if (!node) {
            return;
        }

        var other = node === this.result ? this.calResult : this.result;

        if (other) {
            other.hidden = true;
        }

        node.hidden = false;
        node.className = 'bbe-result bbe-result-' + type + (node === this.calResult ? ' bbe-cal-result' : '');
        node.textContent = message;

        if (typeof node.scrollIntoView === 'function') {
            node.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    };

    /* -------------------------------------------------------------- submit */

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
                    self.months = {};
                    self.form.hidden = true;
                    self.showResult('success', (res.data && res.data.message) ? res.data.message : text('requestSent', 'Request sent'), true);
                    self.resetSelection();
                    self.loadMonth(true);
                    return;
                }

                self.showResult('error', (res && res.data && res.data.message) ? res.data.message : text('error', 'Something went wrong.'), true);
            })
            .catch(function () {
                self.showResult('error', text('error', 'Something went wrong. Please try again.'), true);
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
