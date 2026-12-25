/* Suite editor only. Copying is optional; the readonly URL remains selectable. */
(function () {
    'use strict';

    function ready() {
        var copy = document.getElementById('bbe-calendar-copy');
        var input = document.getElementById('bbe-calendar-export');
        var feedback = document.getElementById('bbe-calendar-copy-feedback');
        var messages = window.bbeCalendarConnections || {};

        if (copy && input && feedback) {
            copy.addEventListener('click', function () {
                function fallback() {
                    input.focus();
                    input.select();
                    try {
                        feedback.textContent = document.execCommand('copy') ? messages.copied : messages.copyFailed;
                    } catch (error) {
                        feedback.textContent = messages.copyFailed;
                    }
                }
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(input.value).then(function () {
                        feedback.textContent = messages.copied;
                    }).catch(fallback);
                } else {
                    fallback();
                }
            });
        }

        document.querySelectorAll('.bbe-calendar-sync-now').forEach(function (link) {
            link.addEventListener('click', function (event) {
                var field = document.getElementById(link.getAttribute('data-input'));
                if (field && field.value !== field.defaultValue) {
                    event.preventDefault();
                    var status = link.parentNode.querySelector('.bbe-calendar-save-first');
                    if (status) {
                        status.textContent = messages.saveFirst;
                    }
                    field.focus();
                }
            });
        });

        var rotate = document.getElementById('bbe-calendar-rotate');
        if (rotate) {
            rotate.addEventListener('click', function (event) {
                if (!window.confirm(messages.rotate)) {
                    event.preventDefault();
                }
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready);
    } else {
        ready();
    }
}());
