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

    // Keep the displayed quote and the submitted comparison in integer cents.
    // This is also the upper bound of the DECIMAL(14,2) booking columns.
    var MAX_PRICE_CENTS = 99999999999999;

    function priceCents(value) {
        var cents = Math.round(Number(value) * 100);
        return Number.isSafeInteger(cents) && cents > 0 && cents <= MAX_PRICE_CENTS ? cents : 0;
    }

    function decimalFromCents(cents) {
        return Math.floor(cents / 100) + '.' + pad(cents % 100);
    }

    function money(cents, currency) {
        var whole = cents % 100 === 0;
        return currency + (cents / 100).toLocaleString(undefined, {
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
        this.rateCents = priceCents(root.getAttribute('data-rate'));
        this.quoteSequence = 0;
        this.appliedQuoteSequence = 0;
        this.suiteGeneration = 0;

        this.checkIn = '';
        this.checkOut = '';
        this.busy = false;

        // Availability of the rendered month: day number -> true/false.
        // The whole selection logic reads this map, never the DOM.
        this.days = {};
        this.months = {};
        this.inflight = {};

        // day-number -> true/false, kept per month so a range spanning two
        // months can be checked even though only one is on screen.
        this.monthDays = {};

        this.calBody = root.querySelector('#bbe-cal-body');
        this.calMonth = root.querySelector('#bbe-cal-month');
        this.loading = root.querySelector('#bbe-cal-loading');
        this.form = root.querySelector('#bbe-request-form');
        this.sumIn = root.querySelector('#bbe-sum-in');
        this.sumOut = root.querySelector('#bbe-sum-out');
        this.totalBox = root.querySelector('#bbe-summary-total');
        this.totalLabel = root.querySelector('#bbe-total-label');
        this.totalAmount = root.querySelector('#bbe-total-amount');
        this.rateBox = root.querySelector('.bbe-rate');
        this.rateLabel = root.querySelector('[data-bbe-rate]');
        this.result = root.querySelector('#bbe-result');
        this.calResult = root.querySelector('#bbe-cal-result');
        this.suiteField = root.querySelector('#bbe-field-suite');
        this.clearBtn = root.querySelector('#bbe-clear-dates');
        this.submitBtn = root.querySelector('#bbe-submit');
        this.fieldIn = root.querySelector('#bbe-field-in');
        this.fieldOut = root.querySelector('#bbe-field-out');

        this.bind();
        this.bindPaymentTooltip();
        this.indexMonth();
        this.refreshSummary();

        // The first month is server-rendered, so warm the neighbours here.
        this.prefetchNeighbours();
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

        var selector = this.root.querySelector('#bbe-suite-select');
        if (selector) {
            selector.addEventListener('change', function () {
                if (self.busy || !selector.value) {
                    selector.value = self.suite;
                    return;
                }
                self.switchSuite(selector.value);
            });
        }

        if (this.clearBtn) {
            this.clearBtn.addEventListener('click', function () {
                if (!self.busy) {
                    self.resetSelection();
                }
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
     * Payment information opens on hover, focus, or tap. A click pins it open
     * until the next click, an outside click, or Escape; pointer users can
     * move from the icon onto the tooltip without it disappearing.
     */
    Booking.prototype.bindPaymentTooltip = function () {
        var note = this.root.querySelector('.bbe-form-note');
        var button = note && note.querySelector('.bbe-payment-info-button');
        var tooltip = note && note.querySelector('.bbe-payment-tooltip');
        var card = tooltip && tooltip.querySelector('.bbe-payment-tooltip-card');
        var form = note && note.closest('.bbe-request-form');

        if (!note || !button || !tooltip || !card || !form) {
            return;
        }

        // Page builders often transform or clip their sections. Moving the
        // tooltip to the document body keeps fixed positioning viewport-based.
        var portal = document.createElement('div');
        var widgetStyle = window.getComputedStyle(this.root);
        portal.className = 'bbe-payment-tooltip-portal';
        ['--bbe-accent', '--bbe-ink', '--bbe-line-strong', '--bbe-radius-sm', '--bbe-bg', '--bbe-font'].forEach(function (name) {
            portal.style.setProperty(name, widgetStyle.getPropertyValue(name));
        });
        portal.appendChild(tooltip);
        document.body.appendChild(portal);

        var pinned = false;
        var hovering = false;
        var touchingTooltip = false;
        var tooltipPointerTimer = null;

        function setOpen(open) {
            tooltip.hidden = !open;
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (open) {
                positionTooltip();
            }
        }

        // Keep the card on-screen even if the icon is near a viewport edge.
        // Fixed positioning also lets it escape the form's overflow clipping.
        function positionTooltip() {
            if (tooltip.hidden) {
                return;
            }

            var viewportWidth = document.documentElement.clientWidth || window.innerWidth;
            var viewportHeight = window.innerHeight;
            var anchor = button.getBoundingClientRect();
            var margin = 8;

            if (anchor.bottom <= 0 || anchor.top >= viewportHeight || anchor.right <= 0 || anchor.left >= viewportWidth) {
                pinned = false;
                hovering = false;
                setOpen(false);
                return;
            }

            var formBox = form.getBoundingClientRect();
            var noteBox = note.getBoundingClientRect();
            var scrollTop = card.scrollTop;
            tooltip.style.width = Math.min(380, viewportWidth - 24, formBox.width) + 'px';
            card.style.maxHeight = '';
            tooltip.classList.remove('is-below');
            var height = tooltip.getBoundingClientRect().height;
            var above = Math.max(0, noteBox.top - margin);
            var below = Math.max(0, viewportHeight - noteBox.bottom - margin);
            var placeBelow = above < height && below > above;
            var available = placeBelow ? below : above;

            tooltip.classList.toggle('is-below', placeBelow);
            card.style.maxHeight = Math.max(32, available - 8) + 'px';
            card.scrollTop = scrollTop;
            var box = tooltip.getBoundingClientRect();
            var minLeft = Math.max(margin, formBox.left);
            var maxLeft = Math.min(viewportWidth - box.width - margin, formBox.right - box.width);
            if (maxLeft < minLeft) {
                minLeft = margin;
                maxLeft = Math.max(margin, viewportWidth - box.width - margin);
            }
            var left = Math.max(minLeft, Math.min(anchor.right - box.width, maxLeft));
            var top = placeBelow ? noteBox.bottom : noteBox.top - box.height;

            tooltip.style.left = left + 'px';
            tooltip.style.top = Math.max(margin, top) + 'px';
        }

        function enter(event) {
            if (event.pointerType === 'mouse') {
                hovering = true;
                setOpen(true);
            }
        }

        function leave(event) {
            if (event.pointerType !== 'mouse') {
                return;
            }
            var related = event.relatedTarget;
            if (related && related.nodeType && (note.contains(related) || tooltip.contains(related))) {
                return;
            }

            hovering = false;
            if (!pinned && document.activeElement !== button) {
                setOpen(false);
            }
        }

        button.addEventListener('pointerenter', enter);
        tooltip.addEventListener('pointerenter', enter);
        note.addEventListener('pointerleave', leave);
        tooltip.addEventListener('pointerleave', leave);

        tooltip.addEventListener('pointerdown', function () {
            window.clearTimeout(tooltipPointerTimer);
            touchingTooltip = true;
        });
        function releaseTooltipPointer() {
            if (touchingTooltip) {
                // Mobile browsers may blur the button after pointerup, just
                // before dispatching the click to the tooltip content.
                tooltipPointerTimer = window.setTimeout(function () {
                    touchingTooltip = false;
                }, 400);
            }
        }
        document.addEventListener('pointerup', releaseTooltipPointer);
        document.addEventListener('pointercancel', releaseTooltipPointer);
        button.addEventListener('focus', function () {
            setOpen(true);
        });
        button.addEventListener('blur', function () {
            if (touchingTooltip) {
                return;
            }
            pinned = false;
            if (!hovering) {
                setOpen(false);
            }
        });
        button.addEventListener('click', function () {
            pinned = !pinned;
            setOpen(pinned);
        });
        button.addEventListener('keydown', function (event) {
            if (tooltip.hidden || card.scrollHeight <= card.clientHeight) {
                return;
            }

            var delta = {
                ArrowDown: 40,
                ArrowUp: -40,
                PageDown: card.clientHeight,
                PageUp: -card.clientHeight
            }[event.key];
            if (delta !== undefined) {
                event.preventDefault();
                card.scrollTop += delta;
            }
        });

        document.addEventListener('click', function (event) {
            if (!note.contains(event.target) && !tooltip.contains(event.target)) {
                pinned = false;
                hovering = false;
                setOpen(false);
            }
            window.clearTimeout(tooltipPointerTimer);
            touchingTooltip = false;
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !tooltip.hidden) {
                pinned = false;
                setOpen(false);
            }
        });
        window.addEventListener('resize', positionTooltip);
        window.addEventListener('scroll', function (event) {
            // Scrolling inside the card should not reset its own scroll position.
            if (!event.target || !event.target.nodeType || !tooltip.contains(event.target)) {
                positionTooltip();
            }
        }, true);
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

        this.monthDays[this.year + '-' + this.month] = this.days;
        this.indexedMonths = this.indexedMonths || {};
        this.indexedMonths[this.year + '-' + this.month] = true;
    };

    /**
     * Availability for a day, looking in the rendered month first and then in
     * every month we have already seen.
     *
     * @return {boolean|undefined} true free, false blocked, undefined unknown.
     */
    Booking.prototype.isFree = function (day) {
        if (this.days[day] !== undefined) {
            return this.days[day];
        }

        var months = this.monthDays || {};

        for (var key in months) {
            if (Object.prototype.hasOwnProperty.call(months, key) && months[key][day] !== undefined) {
                return months[key][day];
            }
        }

        return undefined;
    };

    /**
     * Is every night in [from, to) free? Returns the first blocked day, or 0.
     */
    Booking.prototype.firstBlocked = function (from, to) {
        for (var day = from; day < to; day++) {
            if (this.isFree(day) === false) {
                return day;
            }
        }

        return 0;
    };

    /**
     * Has every night in [from, to) been checked? A range that runs into a
     * month we have never loaded cannot be verified locally.
     */
    Booking.prototype.allKnown = function (from, to) {
        for (var day = from; day < to; day++) {
            if (this.isFree(day) === undefined) {
                return false;
            }
        }

        return true;
    };

    /**
     * How far a check-out may go: the first unavailable night, or 0 when the
     * edge of the rendered month is reached (unknown is not "blocked").
     */
    Booking.prototype.limit = function (from) {
        for (var day = from + 1; day <= from + 92; day++) {
            if (this.isFree(day) === false) {
                return day;
            }
            if (this.isFree(day) === undefined) {
                return 0;
            }
        }

        return 0;
    };

    Booking.prototype.switchSuite = function (suite) {
        if (!suite || this.busy) {
            return;
        }

        if (this.pending && this.pending.abort) {
            this.pending.abort();
        }
        this.suite = suite;
        this.suiteGeneration += 1;
        this.months = {};
        this.monthDays = {};
        this.inflight = {};
        this.days = {};
        this.applyQuote(null, ++this.quoteSequence);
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

        // Paint the shell at once so navigation never feels stalled.
        this.showSkeleton(y, m);

        this.fetchMonth(y, m, false).then(function (data) {
            if (data) {
                self.renderMonth(data);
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

        // Cached months may carry an older quote. Only apply a newer response,
        // and never change the displayed price while a request is being sent.
        if (!this.busy && data._quoteSequence > this.appliedQuoteSequence
            && Object.prototype.hasOwnProperty.call(data, 'quote')) {
            var oldRate = this.rateCents;
            var oldCurrency = this.currency;
            this.applyQuote(data.quote, data._quoteSequence);
            if (oldRate && this.checkIn && this.checkOut
                && (oldRate !== this.rateCents || oldCurrency !== this.currency)) {
                this.showResult('warn', text('priceUpdated', 'The nightly rate or currency has changed. Please review the updated lodging subtotal.'), true);
            }
        }

        this.indexMonth();
        this.paintSelection();
        this.prefetchNeighbours();
    };

    /**
     * Quietly fetch the months either side so the arrows are instant.
     * Runs in idle time and never blocks the UI.
     */
    Booking.prototype.prefetchNeighbours = function () {
        var self = this;

        var run = function () {
            [-1, 1].forEach(function (step) {
                var m = self.month + step;
                var y = self.year;

                if (m > 12) {
                    m = 1;
                    y += 1;
                } else if (m < 1) {
                    m = 12;
                    y -= 1;
                }

                self.fetchMonth(y, m, true);
            });
        };

        if (typeof window.requestIdleCallback === 'function') {
            window.requestIdleCallback(run, { timeout: 1200 });
        } else {
            window.setTimeout(run, 60);
        }
    };

    /**
     * Fetch a month into the cache. Returns a promise.
     *
     * @param {number}  y       Year.
     * @param {number}  m       Month.
     * @param {boolean} quiet   Suppress the spinner (background prefetch).
     */
    Booking.prototype.fetchMonth = function (y, m, quiet) {
        var self = this;
        var key = y + '-' + m;

        if (!this.suite) {
            return Promise.resolve(null);
        }

        if (this.months[key]) {
            return Promise.resolve(this.months[key]);
        }

        // A prefetch may already be fetching this month. Hand back the same
        // promise so a click renders as soon as it lands instead of waiting on
        // a second request that never comes.
        if (this.inflight[key]) {
            if (!quiet && this.loading) {
                this.loading.hidden = false;
            }

            return this.inflight[key];
        }

        var requestedSuite = this.suite;
        var suiteGeneration = this.suiteGeneration;
        var quoteSequence = ++this.quoteSequence;
        var body = new URLSearchParams();
        body.append('action', 'bbe_get_calendar');
        body.append('nonce', nonce);
        body.append('suite', requestedSuite);
        body.append('year', y);
        body.append('month', m);

        var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;

        if (!quiet && this.loading) {
            this.loading.hidden = false;
        }

        // Only one visible request at a time; background ones may overlap.
        if (!quiet && this.pending && this.pending.abort) {
            this.pending.abort();
        }

        if (!quiet) {
            this.pending = controller;
        }

        var request = fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString(),
            signal: controller ? controller.signal : undefined
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res || !res.success || !res.data || self.suiteGeneration !== suiteGeneration) {
                    return null;
                }

                res.data._quoteSequence = quoteSequence;
                self.months[res.data.year + '-' + res.data.month] = res.data;

                return res.data;
            })
            .catch(function (error) {
                if (error && error.name === 'AbortError') {
                    return null;
                }

                if (!quiet && self.suiteGeneration === suiteGeneration) {
                    self.showResult('error', text('error', 'Something went wrong. Please refresh and try again.'));
                }

                return null;
            })
            .finally(function () {
                if (self.inflight[key] === request) {
                    delete self.inflight[key];
                }

                if (!quiet && self.pending === controller) {
                    if (self.loading) {
                        self.loading.hidden = true;
                    }
                    self.pending = null;
                }
            });

        this.inflight[key] = request;

        return request;
    };

    /**
     * Instant paint for a month whose data has not arrived yet: the real
     * weekday header plus greyed placeholders, so the arrows respond at once.
     */
    Booking.prototype.showSkeleton = function (y, m) {
        var names = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
            'August', 'September', 'October', 'November', 'December'];
        var dow = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        var names2 = dow;

        this.calMonth.textContent = names[m - 1] + ' ' + y;

        var first = new Date(y, m - 1, 1).getDay();
        var total = new Date(y, m, 0).getDate();
        var html = '<table class="bbe-calendar is-loading" role="grid"><thead><tr>';

        for (var i = 0; i < 7; i++) {
            html += '<th scope="col">' + names2[i] + '</th>';
        }

        html += '</tr></thead><tbody><tr>';

        for (var b = 0; b < first; b++) {
            html += '<td class="bbe-cal-cell is-empty"></td>';
        }

        var col = first;

        for (var d = 1; d <= total; d++) {
            html += '<td class="bbe-cal-cell is-placeholder"></td>';

            col++;
            if (col === 7) {
                html += '</tr>';
                col = 0;
                if (d < total) {
                    html += '<tr>';
                }
            }
        }

        while (col > 0 && col < 7) {
            html += '<td class="bbe-cal-cell is-empty"></td>';
            col++;
        }

        html += '</tr></tbody></table>';

        this.calBody.innerHTML = html;
        this.days = {};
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

        // A range that crosses into a month we have not loaded yet cannot be
        // verified here. Rather than block the guest, let the server decide.
        if (!this.allKnown(start, day)) {
            this.confirmWithServer(date);
            return;
        }

        this.applyRange(date);
    };

    /**
     * Apply a range. Instant: every night has already been checked locally.
     */
    Booking.prototype.applyRange = function (date) {
        this.checkOut = date;
        this.paintSelection();
        this.refreshSummary();
        this.revealForm();
    };

    /**
     * On narrow screens the calendar stacks above the form, so a guest who has
     * just chosen a check-out can be left staring at dates with no hint that
     * the form is below. Bring it into view once, and never fight the guest if
     * they have already scrolled somewhere else.
     */
    Booking.prototype.revealForm = function () {
        if (!this.form || typeof window === 'undefined') {
            return;
        }

        var stacked = window.matchMedia && window.matchMedia('(max-width: 940px)').matches;

        if (!stacked) {
            return;
        }

        // Let the browser lay out the freshly painted summary first, so the
        // target position is the final one.
        var self = this;

        window.setTimeout(function () {
            var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            var top = self.form.getBoundingClientRect().top + window.pageYOffset - 16;

            if (reduce || typeof self.form.scrollIntoView !== 'function') {
                window.scrollTo(0, top);
                return;
            }

            try {
                window.scrollTo({ top: top, behavior: 'smooth' });
            } catch (e) {
                window.scrollTo(0, top);
            }

            // Focus follows the scroll, so a keyboard user lands in the form
            // rather than back at the top of the calendar.
            var first = self.form.querySelector('input[name="guest_name"]');
            if (first) {
                first.focus({ preventScroll: true });
            }
        }, 60);
    };

    /**
     * Ask the server to confirm a range we could not verify from cached
     * months. Used only for cross-month selections.
     */
    Booking.prototype.confirmWithServer = function (date) {
        var self = this;
        var suiteGeneration = this.suiteGeneration;
        var checkIn = this.checkIn;
        var body = new URLSearchParams();

        function selectionIsCurrent() {
            return !self.busy && self.suiteGeneration === suiteGeneration
                && self.checkIn === checkIn && !self.checkOut;
        }

        body.append('action', 'bbe_check_availability');
        body.append('nonce', nonce);
        body.append('suite', this.suite);
        body.append('check_in', this.checkIn);
        body.append('check_out', date);

        fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!selectionIsCurrent()) {
                    return;
                }
                if (res && res.success) {
                    self.applyRange(date);
                    return;
                }

                self.showResult('warn', (res && res.data && res.data.message) || text('unavailable', 'Those dates are not available.'));
            })
            .catch(function () {
                // Never strand the guest: submit validates again anyway.
                if (selectionIsCurrent()) {
                    self.applyRange(date);
                }
            });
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

    Booking.prototype.applyQuote = function (quote, sequence) {
        if (sequence < this.appliedQuoteSequence) {
            return;
        }
        this.appliedQuoteSequence = sequence;
        this.rateCents = quote && typeof quote.currency_symbol === 'string'
            ? priceCents(quote.nightly_rate) : 0;
        if (quote && typeof quote.currency_symbol === 'string') {
            this.currency = quote.currency_symbol;
        }
        if (this.rateBox) {
            this.rateBox.hidden = !this.rateCents;
        }
        if (this.rateLabel) {
            this.rateLabel.textContent = this.rateCents ? money(this.rateCents, this.currency) : '';
        }
        this.refreshSummary();
    };

    Booking.prototype.subtotalCents = function () {
        if (!this.checkIn || !this.checkOut || !this.rateCents) {
            return 0;
        }
        var nights = toDay(this.checkOut) - toDay(this.checkIn);
        var subtotal = this.rateCents * nights;
        return nights > 0 && Number.isSafeInteger(subtotal) && subtotal <= MAX_PRICE_CENTS ? subtotal : 0;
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
        var subtotal = this.subtotalCents();

        // Before a range is chosen the amount stays as a dash.
        if (this.totalBox) {
            if (this.totalLabel) {
                if (subtotal) {
                    var nights = toDay(this.checkOut) - toDay(this.checkIn);
                    this.totalLabel.textContent = money(this.rateCents, this.currency) + ' × ' + nights + ' ' +
                        (nights === 1 ? text('night', 'night') : text('nights', 'nights'));
                } else if (complete) {
                    this.totalLabel.textContent = text('priceUnavailable', 'The nightly rate is unavailable. Please contact us for assistance.');
                } else {
                    this.totalLabel.textContent = text('selectDatesForTotal', 'Select dates to see the lodging subtotal');
                }
            }

            if (this.totalAmount) {
                this.totalAmount.textContent = subtotal ? money(subtotal, this.currency) : '—';
            }
        }

        if (this.fieldIn) {
            this.fieldIn.value = this.checkIn;
        }

        if (this.fieldOut) {
            this.fieldOut.value = this.checkOut;
        }

        if (this.submitBtn) {
            this.submitBtn.disabled = !complete || !subtotal || this.busy;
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

        var subtotal = this.subtotalCents();
        if (!this.checkIn || !this.checkOut || !subtotal || this.busy) {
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
        data.append('quote_rate', decimalFromCents(this.rateCents));
        data.append('quote_subtotal', decimalFromCents(subtotal));
        data.append('quote_currency', this.currency);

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

                    // The form stays exactly where it is: hiding it left the
                    // panel empty and the guest with no way to request again
                    // without reloading. Only the dates are cleared.
                    if (self.form) {
                        self.form.hidden = false;
                        self.form.removeAttribute('hidden');
                        self.form.style.removeProperty('display');
                    }

                    self.resetSelection();
                    self.showResult('success', (res.data && res.data.message) ? res.data.message : text('requestSent', 'Request sent'), true);
                    self.loadMonth(true);
                    return;
                }

                if (res && res.data && res.data.code === 'price_changed' && res.data.quote) {
                    // No booking was saved. Keep the guest's details and dates,
                    // show the current quote, and require another submission.
                    self.applyQuote(res.data.quote, ++self.quoteSequence);
                    self.showResult('warn', res.data.message || text('priceUpdated', 'Please review the updated lodging subtotal.'), true);
                    return;
                }

                if (res && res.data && res.data.code === 'price_unavailable') {
                    self.applyQuote(null, ++self.quoteSequence);
                    self.showResult('error', res.data.message || text('priceUnavailable', 'The nightly rate is unavailable. Please contact us for assistance.'), true);
                    return;
                }

                // The dates may have become unavailable since the last refresh.
                self.months = {};
                self.loadMonth(true);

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
