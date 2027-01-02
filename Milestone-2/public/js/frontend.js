/**
 * Bluebird Booking — frontend calendar.
 *
 * Performance rules that this file follows:
 *   - month HTML is cached and adjacent months are prefetched
 *   - only the latest navigation may update the visible calendar
 *   - selection reads indexed day states, with no per-day DOM queries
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
    var MONTH_CACHE_MS = 60000;

    function text(key, fallback) {
        return strings[key] || fallback;
    }

    // A cached page can contain an expired nonce and an old month. This
    // read-only endpoint is deliberately independent of the page's nonce.
    function getContext(suite) {
        var body = new URLSearchParams();
        body.set('action', 'bbe_calendar_context');
        if (suite) {
            body.set('suite', suite);
        }

        return fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('Calendar context request failed');
            }
            return response.json();
        }).then(function (response) {
            if (!response || !response.success || !response.data || !response.data.nonce) {
                throw new Error('Calendar context unavailable');
            }
            nonce = response.data.nonce;
            return response.data;
        });
    }

    var nonceRefresh = null;

    function refreshNonce() {
        if (!nonceRefresh) {
            nonceRefresh = getContext('').finally(function () {
                nonceRefresh = null;
            });
        }
        return nonceRefresh;
    }

    // Retry only WordPress's explicit nonce rejection. In particular, never
    // retry a booking submission after an ambiguous network/server failure.
    function publicRequest(body) {
        var sentNonce = nonce;

        function send() {
            body.set('nonce', nonce);
            var encoded = body instanceof URLSearchParams;
            return fetch(ajaxUrl, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: encoded ? { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' } : undefined,
                body: encoded ? body.toString() : body
            });
        }

        return send().then(function (response) {
            if (response.status !== 403) {
                return response;
            }
            return response.clone().text().then(function (message) {
                if (message.trim() !== '-1') {
                    return response;
                }
                return (sentNonce === nonce ? refreshNonce() : Promise.resolve()).then(send);
            });
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('Public request failed');
            }
            return response.json();
        });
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
        this.inflight = {};
        this.cacheVersion = 0;
        this.viewVersion = 0;
        this.selectionVersion = 0;
        this.contextReady = false;
        this.firstDay = 0;
        this.monthNames = MONTHS;
        this.weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

        // day-number -> true/false, kept per month so a range spanning two
        // months can be checked even though only one is on screen.
        this.monthDays = {};

        this.calBody = root.querySelector('#bbe-cal-body');
        this.calMonth = root.querySelector('#bbe-cal-month');
        this.calRetry = root.querySelector('.bbe-cal-retry');
        this.navButtons = root.querySelectorAll('.bbe-cal-nav');
        this.selector = root.querySelector('#bbe-suite-select');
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

        // A full-page cache may still serve markup from before the retry button existed.
        if (!this.calRetry && this.calResult) {
            this.calRetry = document.createElement('button');
            this.calRetry.type = 'button';
            this.calRetry.className = 'bbe-cal-retry';
            this.calRetry.hidden = true;
            this.calRetry.textContent = text('retry', 'Try again');
            this.calResult.parentNode.insertBefore(this.calRetry, this.calResult.nextSibling);
        }

        this.bind();
        this.bindPaymentTooltip();
        this.refreshSummary();
        this.bootstrap();
    }

    Booking.prototype.bind = function () {
        var self = this;

        this.navButtons.forEach(function (btn) {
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

        if (this.selector) {
            this.selector.addEventListener('change', function () {
                self.switchSuite(self.selector.value);
            });
        }

        if (this.calRetry) {
            this.calRetry.addEventListener('click', function () {
                if (self.retryCalendar) {
                    self.retryCalendar();
                }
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

    Booking.prototype.setCalendarBusy = function (busy) {
        this.calBody.setAttribute('aria-busy', busy ? 'true' : 'false');
    };

    Booking.prototype.setNavigationEnabled = function (enabled) {
        this.navButtons.forEach(function (button) {
            button.disabled = !enabled;
        });
    };

    Booking.prototype.showPlaceholder = function (message) {
        this.calBody.innerHTML = '<div class="bbe-cal-placeholder" role="status"></div>';
        this.calBody.firstChild.textContent = message;
        this.days = {};
    };

    Booking.prototype.clearCalendarError = function () {
        if (this.calResult) {
            this.calResult.hidden = true;
            this.calResult.textContent = '';
        }
        if (this.calRetry) {
            this.calRetry.hidden = true;
        }
        this.retryCalendar = null;
    };

    Booking.prototype.calendarError = function (retry) {
        this.setCalendarBusy(false);
        if (this.calResult) {
            this.calResult.className = 'bbe-result bbe-result-error bbe-cal-result';
            this.calResult.textContent = text('calendarError', 'Availability could not be loaded. Please try again.');
            this.calResult.hidden = false;
        }
        if (this.calRetry) {
            this.calRetry.hidden = false;
        }
        this.retryCalendar = retry;
    };

    Booking.prototype.invalidateMonths = function () {
        if (this.loadTimer) {
            window.clearTimeout(this.loadTimer);
            this.loadTimer = null;
        }
        this.cacheVersion++;
        this.months = {};
        this.monthDays = {};
        this.inflight = {};
        this.days = {};
    };

    Booking.prototype.cacheMonth = function (data) {
        data.cachedAt = Date.now();
        this.months[data.year + '-' + data.month] = data;
    };

    Booking.prototype.cachedMonth = function (key) {
        var data = this.months[key];
        if (data && Date.now() - data.cachedAt < MONTH_CACHE_MS && Date.now() >= data.cachedAt) {
            return data;
        }
        delete this.months[key];
        delete this.monthDays[key];
        return null;
    };

    /** Always replace cached page HTML with the site's current, live month. */
    Booking.prototype.bootstrap = function () {
        var self = this;
        var version = ++this.viewVersion;
        var suite = this.suite;
        this.contextReady = false;
        this.invalidateMonths();
        this.clearCalendarError();
        this.setNavigationEnabled(false);
        if (this.selector) {
            this.selector.disabled = true;
        }
        this.setCalendarBusy(true);
        this.calMonth.textContent = text('calendarLoading', 'Loading availability…');
        this.showPlaceholder(text('calendarLoading', 'Loading availability…'));

        getContext(suite).then(function (data) {
            if (version !== self.viewVersion || suite !== self.suite) {
                return;
            }
            self.contextReady = true;
            self.year = data.year;
            self.month = data.month;
            self.monthNames = data.months || MONTHS;
            self.weekdays = data.weekdays || self.weekdays;
            if (typeof data.firstDay === 'number') {
                self.firstDay = data.firstDay;
            }
            if (self.selector) {
                self.selector.disabled = false;
            }
            self.setNavigationEnabled(!!self.suite);

            if (data.html) {
                self.cacheMonth(data);
                self.renderMonth(data);
            } else {
                self.calMonth.textContent = data.title;
                self.showPlaceholder(text('selectSuiteCalendar', 'Select a suite to see availability.'));
                self.setCalendarBusy(false);
            }
        }).catch(function () {
            if (version !== self.viewVersion) {
                return;
            }
            self.calMonth.textContent = text('calendarUnavailable', 'Availability unavailable');
            self.showPlaceholder(text('calendarError', 'Availability could not be loaded. Please try again.'));
            self.calendarError(function () { self.bootstrap(); });
        });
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
            if (Object.prototype.hasOwnProperty.call(months, key) && this.cachedMonth(key) && months[key][day] !== undefined) {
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
        if (!this.contextReady || suite === this.suite) {
            return;
        }

        this.suite = suite;
        this.root.setAttribute('data-suite', suite);
        this.viewVersion++;
        this.invalidateMonths();
        this.resetSelection();
        this.clearCalendarError();
        this.setNavigationEnabled(!!suite);

        if (this.suiteField) {
            this.suiteField.value = suite;
        }

        if (!suite) {
            this.showPlaceholder(text('selectSuiteCalendar', 'Select a suite to see availability.'));
            this.setCalendarBusy(false);
            return;
        }

        this.loadMonth(true);
    };

    Booking.prototype.changeMonth = function (direction) {
        if (!this.contextReady || !this.suite) {
            return;
        }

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

    /** Update the requested month immediately; ignore superseded responses. */
    Booking.prototype.loadMonth = function (force, year, month) {
        if (!this.contextReady || !this.suite) {
            return;
        }

        var self = this;
        var y = year || this.year;
        var m = month || this.month;
        var key = y + '-' + m;
        var suite = this.suite;
        var generation = this.cacheVersion;
        var version = ++this.viewVersion;

        if (this.loadTimer) {
            window.clearTimeout(this.loadTimer);
            this.loadTimer = null;
        }
        this.year = y;
        this.month = m;
        this.root.setAttribute('data-year', y);
        this.root.setAttribute('data-month', m);
        this.clearCalendarError();

        var cached = !force && this.cachedMonth(key);
        if (cached) {
            this.renderMonth(cached);
            return;
        }
        if (force) {
            delete this.months[key];
        }

        this.showSkeleton(y, m);
        this.setCalendarBusy(true);
        var fetchTarget = function () {
            self.loadTimer = null;
            self.fetchMonth(y, m).then(function (data) {
                if (version === self.viewVersion && generation === self.cacheVersion && suite === self.suite) {
                    self.renderMonth(data);
                }
            }).catch(function () {
                if (version === self.viewVersion && generation === self.cacheVersion && suite === self.suite) {
                    self.calendarError(function () { self.loadMonth(true, y, m); });
                }
            });
        };

        // Reuse a prefetch immediately; coalesce a burst of uncached clicks.
        if (this.inflight[key]) {
            fetchTarget();
        } else {
            this.loadTimer = window.setTimeout(fetchTarget, 40);
        }
    };

    Booking.prototype.renderMonth = function (data) {
        this.clearCalendarError();
        this.calBody.innerHTML = data.html;
        this.calMonth.textContent = data.title;
        this.year = data.year;
        this.month = data.month;
        this.root.setAttribute('data-year', data.year);
        this.root.setAttribute('data-month', data.month);

        if (typeof data.rate === 'number') {
            this.rate = data.rate;
        }
        if (data.currency) {
            this.currency = data.currency;
        }
        if (typeof data.minNights === 'number') {
            this.minNights = data.minNights;
        }
        if (typeof data.firstDay === 'number') {
            this.firstDay = data.firstDay;
        }

        var rate = this.root.querySelector('[data-bbe-rate]');
        var rateWrap = this.root.querySelector('.bbe-rate');
        var minLabel = this.root.querySelector('.bbe-cal-min');
        if (rate && typeof data.rateLabel === 'string') {
            rate.textContent = data.rateLabel;
        }
        if (rateWrap) {
            rateWrap.hidden = !(this.rate > 0);
        }
        if (minLabel && data.minLabel) {
            minLabel.textContent = data.minLabel;
        }

        this.indexMonth();
        this.paintSelection();
        this.refreshSummary();
        this.setCalendarBusy(false);
        this.prefetchNeighbours();
    };

    /** Quietly warm adjacent months without racing later navigation. */
    Booking.prototype.prefetchNeighbours = function () {
        var self = this;
        var year = this.year;
        var month = this.month;
        var suite = this.suite;
        var version = this.viewVersion;
        var generation = this.cacheVersion;

        var run = function () {
            if (version !== self.viewVersion || generation !== self.cacheVersion || suite !== self.suite) {
                return;
            }
            [-1, 1].forEach(function (step) {
                var m = month + step;
                var y = year;

                if (m > 12) {
                    m = 1;
                    y += 1;
                } else if (m < 1) {
                    m = 12;
                    y -= 1;
                }

                self.fetchMonth(y, m).catch(function () {});
            });
        };

        if (typeof window.requestIdleCallback === 'function') {
            window.requestIdleCallback(run, { timeout: 1200 });
        } else {
            window.setTimeout(run, 60);
        }
    };

    /** Fetch once per month and suite; old suite data never enters a new cache. */
    Booking.prototype.fetchMonth = function (y, m) {
        var self = this;
        var key = y + '-' + m;
        var suite = this.suite;
        var generation = this.cacheVersion;
        var inflight = this.inflight;

        if (!suite) {
            return Promise.reject(new Error('Suite not selected'));
        }
        var cached = this.cachedMonth(key);
        if (cached) {
            return Promise.resolve(cached);
        }
        if (inflight[key]) {
            return inflight[key];
        }

        var body = new URLSearchParams();
        body.set('action', 'bbe_get_calendar');
        body.set('suite', suite);
        body.set('year', y);
        body.set('month', m);

        var request = publicRequest(body).then(function (response) {
            var data = response && response.data;
            if (!response || !response.success || !data || typeof data.html !== 'string' || data.year !== y || data.month !== m) {
                throw new Error('Calendar month unavailable');
            }
            if (generation === self.cacheVersion && suite === self.suite) {
                self.cacheMonth(data);
            }
            return data;
        });
        request = request.finally(function () {
            if (inflight[key] === request) {
                delete inflight[key];
            }
        });
        inflight[key] = request;
        return request;
    };

    /** Paint a localized, correctly aligned skeleton while the month loads. */
    Booking.prototype.showSkeleton = function (y, m) {
        this.calMonth.textContent = (this.monthNames[m - 1] || MONTHS[m - 1]) + ' ' + y;

        var table = document.createElement('table');
        table.className = 'bbe-calendar is-loading';
        table.setAttribute('aria-hidden', 'true');
        var headRow = table.createTHead().insertRow();
        for (var i = 0; i < 7; i++) {
            var th = document.createElement('th');
            th.scope = 'col';
            th.textContent = this.weekdays[(this.firstDay + i) % 7];
            headRow.appendChild(th);
        }

        var first = (new Date(Date.UTC(y, m - 1, 1)).getUTCDay() - this.firstDay + 7) % 7;
        var total = new Date(Date.UTC(y, m, 0)).getUTCDate();
        var tbody = table.createTBody();
        var row;
        var count = first + total;
        var cells = Math.ceil(count / 7) * 7;

        for (var cell = 0; cell < cells; cell++) {
            if (cell % 7 === 0) {
                row = tbody.insertRow();
            }
            var td = row.insertCell();
            if (cell < first || cell >= count) {
                td.className = 'bbe-cal-cell is-empty';
            } else {
                td.className = 'bbe-cal-cell is-placeholder';
                var span = document.createElement('span');
                span.className = 'bbe-day';
                td.appendChild(span);
            }
        }

        this.calBody.innerHTML = '';
        this.calBody.appendChild(table);
        this.days = {};
    };

    /* ----------------------------------------------------------- selection */

    Booking.prototype.pickDate = function (date) {
        if (!this.contextReady || !this.suite || this.calBody.getAttribute('aria-busy') === 'true') {
            return;
        }
        if (!this.cachedMonth(this.year + '-' + this.month)) {
            this.resetSelection();
            this.loadMonth(true);
            this.showResult('warn', text('calendarRefreshing', 'Refreshing availability. Please select your dates again.'));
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
        this.selectionVersion++;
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
        var body = new URLSearchParams();
        var version = ++this.selectionVersion;
        var suite = this.suite;
        var checkIn = this.checkIn;

        body.set('action', 'bbe_check_availability');
        body.set('suite', suite);
        body.set('check_in', checkIn);
        body.set('check_out', date);

        publicRequest(body).then(function (res) {
            if (version !== self.selectionVersion || suite !== self.suite || checkIn !== self.checkIn) {
                return;
            }
            if (res && res.success) {
                self.applyRange(date);
                return;
            }

            self.showResult('warn', (res && res.data && res.data.message) || text('unavailable', 'Those dates are not available.'));
        }).catch(function () {
            if (version === self.selectionVersion && suite === self.suite && checkIn === self.checkIn) {
                self.showResult('error', text('error', 'Something went wrong. Please try again.'));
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
        this.selectionVersion++;
        this.checkIn = date;
        this.checkOut = '';
        this.paintSelection();
        this.refreshSummary();
    };

    Booking.prototype.resetSelection = function () {
        this.selectionVersion++;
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

        // The total is always present in the design. Before a range is chosen
        // it shows a dash, so the summary never changes height as the guest
        // clicks.
        if (this.totalBox) {
            if (this.totalLabel) {
                if (complete && this.rate > 0) {
                    var nights = toDay(this.checkOut) - toDay(this.checkIn);
                    this.totalLabel.textContent = money(this.rate, this.currency) + ' × ' + nights + ' ' +
                        (nights === 1 ? text('night', 'night') : text('nights', 'nights'));
                } else {
                    this.totalLabel.textContent = text('selectDatesForTotal', 'Select dates to see the total');
                }
            }

            if (this.totalAmount) {
                this.totalAmount.textContent = (complete && this.rate > 0)
                    ? money(this.rate * (toDay(this.checkOut) - toDay(this.checkIn)), this.currency)
                    : '—';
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
        data.set('action', 'bbe_submit_booking');
        data.set('suite', this.suite);
        data.set('check_in', this.checkIn);
        data.set('check_out', this.checkOut);

        this.busy = true;

        if (button) {
            button.disabled = true;
            button.innerHTML = '<span class="bbe-spinner"></span> ' + text('submitting', 'Sending…');
        }

        publicRequest(data)
            .then(function (res) {
                if (res && res.success) {
                    self.invalidateMonths();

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

                // The guest has just been told the dates are gone. Their grid
                // is from before the calendar was refreshed, so redraw it from
                // the server instead of leaving them looking at dates that are
                // already taken.
                self.invalidateMonths();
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
