/**
 * Bluebird Booking — admin scripts.
 */
(function ($) {
    'use strict';

    var cfg = window.bbeAdmin || {};
    var strings = cfg.i18n || {};

    function t(key, fallback) {
        return strings[key] || fallback;
    }

    function post(action, data) {
        return $.ajax({
            url: cfg.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: $.extend({ action: action, nonce: cfg.nonce }, data || {})
        });
    }

    function busy($btn, label) {
        $btn.data('bbe-original', $btn.html()).prop('disabled', true).text(label || t('saving', 'Saving…'));
    }

    function unbusy($btn) {
        $btn.prop('disabled', false).html($btn.data('bbe-original'));
    }

    /* ------------------------------------------------------------------ modal */

    var modalTrigger = null;
    var previousOverflow = '';

    function openModal(html) {
        var $modal = $('#bbe-modal');
        if (!$modal.length) return;
        if ($modal.prop('hidden')) {
            modalTrigger = document.activeElement;
            previousOverflow = document.body.style.overflow;
        }
        if (typeof html === 'string') {
            $('#bbe-modal-body').html(html);
        }
        $modal.prop('hidden', false);
        document.body.style.overflow = 'hidden';
        $modal.find('.bbe-modal-x').trigger('focus');
    }

    function closeModal() {
        var $modal = $('#bbe-modal');
        if (!$modal.length || $modal.prop('hidden')) return;
        $modal.prop('hidden', true);
        if (!$modal.data('persistent')) {
            $('#bbe-modal-body').empty();
        }
        document.body.style.overflow = previousOverflow;
        if (modalTrigger && document.contains(modalTrigger)) modalTrigger.focus();
        modalTrigger = null;
    }

    $(document).on('click', '[data-bbe-close]', closeModal);

    $(document).on('keydown', function (event) {
        var $modal = $('#bbe-modal');
        if (!$modal.length || $modal.prop('hidden')) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closeModal();
        } else if (event.key === 'Tab') {
            var $focusable = $modal.find('a[href], button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex="0"]').filter(':visible');
            if (!$focusable.length) return;
            var first = $focusable.first()[0];
            var last = $focusable.last()[0];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });

    /* --------------------------------------------------------- booking actions */

    function statusAction(button, status, confirmText) {
        var $btn = $(button);
        var id = $btn.data('id');

        if (confirmText && !window.confirm(confirmText)) {
            return;
        }

        busy($btn);

        post('bbe_update_booking_status', { booking_id: id, status: status })
            .done(function (res) {
                if (res && res.success) {
                    window.location.reload();
                } else {
                    window.alert((res.data && res.data.message) || t('error', 'Something went wrong.'));
                    unbusy($btn);
                }
            })
            .fail(function () {
                window.alert(t('error', 'Something went wrong.'));
                unbusy($btn);
            });
    }

    $(document).on('click', '.bbe-btn-approve', function () {
        statusAction(this, 'approved', t('confirmApprove', 'Approve this booking?'));
    });

    $(document).on('click', '.bbe-btn-reject', function () {
        statusAction(this, 'rejected', t('confirmReject', 'Reject this booking?'));
    });

    $(document).on('click', '.bbe-btn-cancel', function () {
        statusAction(this, 'cancelled', t('confirmCancel', 'Cancel this booking?'));
    });

    $(document).on('click', '.bbe-btn-delete', function () {
        var $btn = $(this);

        if (!window.confirm(t('confirmDelete', 'Delete this booking permanently?'))) {
            return;
        }

        busy($btn);

        post('bbe_delete_booking', { booking_id: $btn.data('id') })
            .done(function () {
                window.location.reload();
            })
            .fail(function () {
                window.alert(t('error', 'Something went wrong.'));
                unbusy($btn);
            });
    });

    $(document).on('click', '.bbe-btn-view', function () {
        var $btn = $(this);
        $btn.prop('disabled', true).addClass('is-loading').attr('aria-busy', 'true');

        post('bbe_get_booking_details', { booking_id: $btn.data('id') })
            .done(function (res) {
                if (res && res.success) {
                    openModal(res.data.html);
                } else {
                    window.alert((res && res.data && res.data.message) || t('error', 'Something went wrong.'));
                }
            })
            .fail(function () {
                window.alert(t('error', 'Something went wrong.'));
            })
            .always(function () {
                $btn.prop('disabled', false).removeClass('is-loading').removeAttr('aria-busy');
            });
    });

    /* -------------------------------------------------------- manual blocks */

    function filterManualBlocks() {
        var property = String($('#bbe-manual-blocks-filter').val() || '0');
        var visible = 0;
        $('#bbe-manual-blocks-table tbody tr').each(function () {
            var show = property === '0' || String($(this).data('property')) === property;
            $(this).prop('hidden', !show);
            if (show) visible++;
        });
        $('#bbe-manual-table-wrap').prop('hidden', visible === 0);
        $('#bbe-manual-blocks-empty').prop('hidden', visible !== 0);
    }

    function refreshAdminCalendar() {
        var $calendar = $('#bbe-cal-wrap');
        if (!$calendar.length || !$calendar.data('property')) return;
        post('bbe_admin_get_calendar', {
            year: $calendar.data('year'),
            month: $calendar.data('month'),
            property: $calendar.data('property')
        }).done(function (res) {
            if (res && res.success && res.data && typeof res.data.html === 'string') {
                $calendar.html(res.data.html);
            } else {
                window.alert(t('calendarRefreshError', 'The block was removed, but the calendar could not refresh. Reload the page.'));
            }
        }).fail(function () {
            window.alert(t('calendarRefreshError', 'The block was removed, but the calendar could not refresh. Reload the page.'));
        });
    }

    $('#bbe-manual-blocks-trigger').on('click', function () {
        filterManualBlocks();
        openModal();
    });
    $(document).on('change', '#bbe-manual-blocks-filter', filterManualBlocks);

    $(document).on('click', '.bbe-btn-unblock', function () {
        var $btn = $(this);

        if (!window.confirm(t('confirmUnblock', 'Remove this blocked range?'))) {
            return;
        }

        busy($btn);

        post('bbe_delete_blocked_date', { block_id: $btn.data('id') })
            .done(function (res) {
                if (!res || !res.success) {
                    window.alert((res && res.data && res.data.message) || t('error', 'Something went wrong.'));
                    unbusy($btn);
                    return;
                }
                $btn.closest('tr').remove();
                filterManualBlocks();
                refreshAdminCalendar();
            })
            .fail(function (xhr) {
                var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
                window.alert(message || t('error', 'Something went wrong.'));
                unbusy($btn);
            });
    });

    /* ----------------------------------------------------------- block panel */

    $('#bbe-block-trigger').on('click', function () {
        $('#bbe-block-panel').prop('hidden', false);
        $('#bbe-block-start').focus();
    });

    $('#bbe-block-cancel').on('click', function () {
        $('#bbe-block-panel').prop('hidden', true);
    });

    $('#bbe-block-save').on('click', function () {
        var $btn = $(this);
        var $result = $('#bbe-block-result');
        var start = $('#bbe-block-start').val();
        var end = $('#bbe-block-end').val();
        var reason = $('#bbe-block-reason').val();
        var property = $('#bbe-cal-wrap').data('property');

        if (!start || !end) {
            $result.attr('class', 'bbe-result is-error').text('Please choose a start and end date.');
            return;
        }

        busy($btn);

        post('bbe_save_blocked_dates', {
            property: property,
            start_date: start,
            end_date: end,
            reason: reason
        })
            .done(function (res) {
                if (res && res.success) {
                    if (res.data && res.data.bookings > 0) {
                        if (!window.confirm(t('overlap', 'These dates overlap an existing booking. Block anyway?'))) {
                            return;
                        }
                    }
                    $result.attr('class', 'bbe-result is-ok').text((res.data && res.data.message) || 'Dates blocked.');
                    setTimeout(function () { window.location.reload(); }, 600);
                } else {
                    $result.attr('class', 'bbe-result is-error').text((res.data && res.data.message) || t('error', 'Something went wrong.'));
                }
            })
            .fail(function () {
                $result.attr('class', 'bbe-result is-error').text(t('error', 'Something went wrong.'));
            })
            .always(function () {
                unbusy($btn);
            });
    });

    /* --------------------------------------------------------------- calendar */

    $('#bbe-cal-wrap').on('click', '.bbe-cell', function () {
        var date = $(this).data('date');
        if (!date || !$('#bbe-block-panel').length) {
            return;
        }

        $('#bbe-block-panel').prop('hidden', false);

        if (!$('#bbe-block-start').val() || $('#bbe-block-end').val()) {
            $('#bbe-block-start').val(date);
            $('#bbe-block-end').val('');
        } else {
            $('#bbe-block-end').val(date);
        }
    });

    /* ------------------------------------------ calendar connections (1.5.1) */

    var feedsDirty = false;

    function reindexFeedChecks() {
        $('#bbe-feeds .bbe-feed-row').each(function (index) {
            $(this).find('input[type="checkbox"]').attr('name', 'bbe_feed_enabled[' + index + ']');
        });
    }

    $('#bbe-feeds').on('input change', 'input, select', function () {
        feedsDirty = true;
    });

    $('#bbe-add-feed').on('click', function () {
        var $row = $('#bbe-feeds .bbe-feed-row').first().clone();
        $row.find('input[type="text"], input[type="hidden"]').val('');
        $row.find('input[type="checkbox"]').prop('checked', true);
        $row.find('.bbe-sync-feed').prop('disabled', true).attr('data-feed', '').data('feed', '');
        $row.find('.bbe-feed-status').empty();
        $('#bbe-feeds').append($row);
        reindexFeedChecks();
        feedsDirty = true;
        $row.find('.bbe-feed-label').trigger('focus');
    });

    $(document).on('click', '.bbe-feed-remove', function () {
        var $row = $(this).closest('.bbe-feed-row');
        if ($row.find('input[name="bbe_feed_id[]"]').val() && !window.confirm(t('confirmFeedRemove', 'Remove this calendar?'))) {
            return;
        }
        if ($('#bbe-feeds .bbe-feed-row').length > 1) {
            $row.remove();
        } else {
            $row.find('input[type="text"], input[type="hidden"]').val('');
            $row.find('input[type="checkbox"]').prop('checked', true);
            $row.find('.bbe-sync-feed').prop('disabled', true).attr('data-feed', '').data('feed', '');
            $row.find('.bbe-feed-status').empty();
        }
        reindexFeedChecks();
        feedsDirty = true;
    });

    $(document).on('click', '.bbe-sync-feed', function () {
        var $btn = $(this);
        var $out = $btn.closest('.bbe-feed-row').find('.bbe-feed-status');
        if (feedsDirty) {
            $out.text(t('saveFeedsFirst', 'Update the suite before syncing changes.'));
            return;
        }
        busy($btn, t('syncing', 'Syncing…'));
        post('bbe_ical_sync_feed', { property: $btn.data('property'), feed: $btn.data('feed') })
            .done(function (res) {
                $out.text(res && res.data && res.data.message ? res.data.message : t('error', 'Something went wrong.'));
            })
            .fail(function (xhr) {
                $out.text(xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || t('error', 'Something went wrong.'));
            })
            .always(function () { unbusy($btn); });
    });

    $('#bbe-sync-all').on('click', function () {
        var $btn = $(this);
        var $out = $('#bbe-sync-all-result');
        var jobs = $('.bbe-sync-job').toArray();
        var index = 0;
        var succeeded = 0;
        var failed = 0;
        if (!jobs.length) {
            $out.text(t('noFeeds', 'No active calendars are connected.'));
            return;
        }
        busy($btn, t('syncing', 'Syncing…'));
        function next() {
            if (index === jobs.length) {
                $out.text(t('syncComplete', 'Finished: %1$d synchronized, %2$d failed.').replace('%1$d', succeeded).replace('%2$d', failed));
                unbusy($btn);
                return;
            }
            var $job = $(jobs[index]);
            var $line = $job.find('.bbe-sync-line-result');
            $out.text(t('syncProgress', 'Syncing calendars: %1$d of %2$d').replace('%1$d', index + 1).replace('%2$d', jobs.length));
            $line.text(t('syncing', 'Syncing…'));
            post('bbe_ical_sync_feed', { property: $job.data('property'), feed: $job.data('feed') })
                .done(function (res) {
                    if (res && res.success) {
                        succeeded++;
                    } else {
                        failed++;
                    }
                    $line.text(res && res.data && res.data.message ? res.data.message : t('error', 'Something went wrong.'));
                })
                .fail(function (xhr) {
                    failed++;
                    $line.text(xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || t('error', 'Something went wrong.'));
                })
                .always(function () { index++; next(); });
        }
        next();
    });

    $(document).on('click', '.bbe-regen-token', function () {
        var $btn = $(this);
        if (!window.confirm(t('confirmToken', 'Regenerate this export URL?'))) {
            return;
        }
        busy($btn);
        post('bbe_ical_rotate_token', { property: $btn.data('property') })
            .done(function (res) {
                if (res && res.success && res.data.url) {
                    $btn.siblings('.bbe-copy-input').val(res.data.url).trigger('select');
                } else {
                    window.alert(res && res.data && res.data.message || t('error', 'Something went wrong.'));
                }
            })
            .fail(function (xhr) {
                window.alert(xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message || t('error', 'Something went wrong.'));
            })
            .always(function () { unbusy($btn); });
    });

    $(document).on('click', '.bbe-copy-btn', function () {
        var $btn = $(this);
        var $input = $btn.siblings('.bbe-copy-input');
        var original = $btn.text();
        function show(message) {
            $btn.text(message);
            setTimeout(function () { $btn.text(original); }, 1800);
        }
        function fallback() {
            $input.trigger('focus').trigger('select');
            try {
                show(document.execCommand('copy') ? t('copied', 'Copied') : t('copyFailed', 'Select and copy the URL manually.'));
            } catch (error) {
                show(t('copyFailed', 'Select and copy the URL manually.'));
            }
        }
        if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
            navigator.clipboard.writeText($input.val()).then(function () { show(t('copied', 'Copied')); }).catch(fallback);
        } else {
            fallback();
        }
    });

    /* --------------------------------------------------------------- gallery */

    var galleryFrame = null;

    function refreshGallery() {
        var $gallery = $('#bbe-gallery');
        var ids = [];

        $gallery.find('.bbe-gallery-item').each(function () {
            ids.push($(this).data('id'));
        });

        $('#bbe-gallery-ids').val(ids.join(','));
    }

    $(document).on('click', '#bbe-gallery-add', function (e) {
        e.preventDefault();

        if (!window.wp || !window.wp.media) {
            window.alert(t('noMedia', 'The media library is not available on this screen.'));
            return;
        }

        if (!galleryFrame) {
            galleryFrame = window.wp.media({
                title: t('addImages', 'Add Images'),
                button: { text: t('useImages', 'Use these images') },
                library: { type: 'image' },
                multiple: 'add'
            });

            galleryFrame.on('select', function () {
                var selection = galleryFrame.state().get('selection');

                selection.each(function (attachment) {
                    var data = attachment.toJSON();
                    var size = data.sizes && (data.sizes.medium || data.sizes.thumbnail);
                    var url = size ? size.url : data.url;

                    if ($('#bbe-gallery .bbe-gallery-item[data-id="' + data.id + '"]').length) {
                        return;
                    }

                    var $item = $('<div class="bbe-gallery-item" />').attr('data-id', data.id);
                    $item.append($('<img />').attr('src', url).attr('alt', ''));
                    $item.append('<button type="button" class="bbe-gallery-remove" aria-label="' +
                        t('removeImage', 'Remove image') + '">&times;</button>');

                    $('#bbe-gallery').append($item);
                });

                refreshGallery();
            });
        }

        galleryFrame.open();
    });

    $(document).on('click', '.bbe-gallery-remove', function (e) {
        e.preventDefault();
        $(this).closest('.bbe-gallery-item').remove();
        refreshGallery();
    });

    /* Drag to reorder: the DOM order is the gallery order. */
    (function () {
        var dragEl = null;

        $(document).on('dragstart', '.bbe-gallery-item', function (e) {
            dragEl = this;
            $(this).addClass('is-dragging');
            if (e.originalEvent && e.originalEvent.dataTransfer) {
                e.originalEvent.dataTransfer.effectAllowed = 'move';
                // Firefox needs data set for a drag to start at all.
                e.originalEvent.dataTransfer.setData('text/plain', '');
            }
        });

        $(document).on('dragend', '.bbe-gallery-item', function () {
            $(this).removeClass('is-dragging');
            dragEl = null;
            refreshGallery();
        });

        $(document).on('dragover', '#bbe-gallery', function (e) {
            e.preventDefault();
        });

        $(document).on('drop', '#bbe-gallery', function (e) {
            e.preventDefault();

            if (!dragEl) {
                return;
            }

            var target = $(e.target).closest('.bbe-gallery-item')[0];

            if (target && target !== dragEl) {
                $(dragEl).insertBefore(target);
            } else if (!target) {
                $(this).append(dragEl);
            }

            refreshGallery();
        });
    })();

    /* ------------------------------------------------- rate is required */

    (function () {
        var $rate = $('#bbe_nightly_rate');
        var $note = $('#bbe-rate-note');

        if (!$rate.length) {
            return;
        }

        function hasRate() {
            var value = parseFloat(String($rate.val()).replace(',', '.'));
            return !isNaN(value) && value > 0;
        }

        function updateRateNote() {
            if (!$note.length) {
                return;
            }
            $note.prop('hidden', hasRate());
        }

        $rate.on('input change', updateRateNote);
        updateRateNote();

        // Catch the click before WordPress submits, so the message appears
        // next to the field instead of the page reloading to a draft.
        $('#publish, #save-post').on('click', function (e) {
            if (hasRate()) {
                return;
            }

            e.preventDefault();
            e.stopImmediatePropagation();

            $rate.trigger('focus');

            if ($note.length) {
                $note.prop('hidden', false);
                $note[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
            } else {
                window.alert(t('rateRequired', 'Please enter a nightly rate before publishing this suite.'));
            }
        });
    })();

    /* ------------------------------------------------------------ colour fields */

    if ($.fn.wpColorPicker) {
        $('.bbe-color').wpColorPicker();
    }

    /* --------------------------------------------------- created-booking form */

    $(document).on('click', '#bbe-create-booking', function () {
        var $btn = $(this);

        busy($btn);

        post('bbe_create_booking', {
            property: $('#bbe-new-property').val(),
            guest_name: $('#bbe-new-name').val(),
            guest_email: $('#bbe-new-email').val(),
            guest_phone: $('#bbe-new-phone').val(),
            guest_count: $('#bbe-new-guests').val(),
            check_in: $('#bbe-new-in').val(),
            check_out: $('#bbe-new-out').val(),
            auto_approve: $('#bbe-new-approve').is(':checked') ? 1 : 0
        })
            .done(function (res) {
                if (res && res.success) {
                    window.location.reload();
                } else {
                    window.alert((res.data && res.data.message) || t('error', 'Something went wrong.'));
                }
            })
            .fail(function (xhr) {
                var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
                window.alert(message || t('error', 'Something went wrong.'));
            })
            .always(function () {
                unbusy($btn);
            });
    });
})(jQuery);
