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

    function openModal(html) {
        $('#bbe-modal-body').html(html);
        $('#bbe-modal').prop('hidden', false);
        $('body').css('overflow', 'hidden');
    }

    function closeModal() {
        $('#bbe-modal').prop('hidden', true);
        $('#bbe-modal-body').empty();
        $('body').css('overflow', '');
    }

    $(document).on('click', '[data-bbe-close]', closeModal);

    $(document).on('keyup', function (event) {
        if (event.key === 'Escape' && !$('#bbe-modal').prop('hidden')) {
            closeModal();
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
        busy($btn);

        post('bbe_get_booking_details', { booking_id: $btn.data('id') })
            .done(function (res) {
                if (res && res.success) {
                    openModal(res.data.html);
                }
            })
            .always(function () {
                unbusy($btn);
            });
    });

    /* ------------------------------------------------------ blocked dates page */

    $(document).on('click', '.bbe-btn-unblock', function () {
        var $btn = $(this);

        if (!window.confirm(t('confirmUnblock', 'Remove this blocked range?'))) {
            return;
        }

        busy($btn);

        post('bbe_delete_blocked_date', { block_id: $btn.data('id') })
            .done(function () {
                window.location.reload();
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

    /* ------------------------------------------------------------- sync tools */

    $(document).on('click', '.bbe-sync-now', function () {
        var $btn = $(this);
        var $out = $btn.siblings('.bbe-sync-result');

        busy($btn, t('syncing', 'Syncing…'));

        post('bbe_sync_now', { property: $btn.data('property') })
            .done(function (res) {
                if (res && res.success) {
                    $out.text(res.data.message);
                    setTimeout(function () { window.location.reload(); }, 1200);
                } else {
                    $out.text((res.data && res.data.message) || t('error', 'Something went wrong.'));
                }
            })
            .fail(function (xhr) {
                var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
                $out.text(message || t('error', 'Something went wrong.'));
            })
            .always(function () {
                unbusy($btn);
            });
    });

    $('#bbe-sync-all').on('click', function () {
        var $btn = $(this);
        var $cards = $('.bbe-feed-card');
        var total = $cards.length;
        var done = 0;

        if (!total) {
            return;
        }

        busy($btn, t('syncing', 'Syncing…'));

        $cards.each(function () {
            var $rotate = $(this).find('.bbe-regen-token');
            post('bbe_sync_now', { property: $rotate.data('property') }).always(function () {
                done++;
                if (done === total) {
                    window.location.reload();
                }
            });
        });
    });

    $(document).on('click', '.bbe-purge-imported', function () {
        var $btn = $(this);

        if (!window.confirm(t('confirmPurge', 'Remove all imported dates for this suite?'))) {
            return;
        }

        busy($btn);

        post('bbe_purge_imported', { property: $btn.data('property') })
            .done(function (res) {
                var $out = $btn.siblings('.bbe-sync-result');
                $out.text(res && res.data ? res.data.message : '');
                setTimeout(function () { window.location.reload(); }, 1200);
            })
            .fail(function () {
                window.alert(t('error', 'Something went wrong.'));
            })
            .always(function () {
                unbusy($btn);
            });
    });

    $(document).on('click', '.bbe-regen-token', function () {
        var $btn = $(this);

        if (!window.confirm(t('confirmToken', 'Generate a new export URL?'))) {
            return;
        }

        busy($btn);

        post('bbe_regenerate_token', { property: $btn.data('property') })
            .done(function (res) {
                if (res && res.success && res.data.url) {
                    var $input = $btn.closest('.bbe-copy-row').find('.bbe-copy-input');
                    $input.val(res.data.url).trigger('select');
                }
            })
            .always(function () {
                unbusy($btn);
            });
    });

    /* ------------------------------------------------------------------- copy */

    $(document).on('click', '.bbe-copy-btn', function () {
        var $btn = $(this);
        var $input = $btn.siblings('.bbe-copy-input');

        function done() {
            var original = $btn.text();
            $btn.text(t('copied', 'Copied'));
            setTimeout(function () { $btn.text(original); }, 1600);
        }

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText($input.val()).then(done);
        } else {
            $input.trigger('select');
            document.execCommand('copy');
            done();
        }
    });

    /* ---------------------------------------------------- suite editor feeds */

    $('#bbe-add-feed').on('click', function () {
        var $row = $('#bbe-feeds .bbe-feed-row').first().clone();

        $row.find('input[type="text"], input[type="url"]').val('');
        $row.find('input[type="hidden"]').val('');
        $row.find('input[type="checkbox"]').prop('checked', true);
        $row.find('.bbe-feed-status').remove();

        $('#bbe-feeds').append($row);
        $row.find('.bbe-feed-label').focus();
    });

    $(document).on('click', '.bbe-feed-remove', function () {
        var $row = $(this).closest('.bbe-feed-row');

        if ($('#bbe-feeds .bbe-feed-row').length > 1) {
            $row.remove();
        } else {
            $row.find('input[type="text"], input[type="url"]').val('');
            $row.find('input[type="hidden"]').val('');
        }
    });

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
