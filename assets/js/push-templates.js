/* App Push Notification Templates (Rest API settings) */
(function ($) {
    'use strict';

    var cfg = window.wpemPushTemplates || { events: {}, samples: {}, i18n: {} };

    var $event = $('#wpem-push-event');
    var $title = $('#wpem-push-title');
    var $msg = $('#wpem-push-message');

    // Reset buttons ask for confirmation.
    $(document).on('click', '.wpem-push-confirm', function (e) {
        var text = $(this).data('confirm');
        if (text && !window.confirm(text)) {
            e.preventDefault();
        }
    });

    // Activation toggle: saved straight away, no page reload.
    $(document).on('change', '.wpem-push-toggle', function () {
        var $box = $(this);
        var enabled = $box.is(':checked');
        var $row = $box.closest('tr');

        $box.prop('disabled', true);
        $.post(cfg.ajaxUrl, {
            action: 'wpem_rest_toggle_push_template',
            nonce: cfg.nonce,
            notification_event: $box.data('event'),
            enabled: enabled ? 1 : 0
        }).done(function (res) {
            if (res && res.success) {
                $row.toggleClass('is-inactive', !enabled);
            } else {
                $box.prop('checked', !enabled);
                window.alert((cfg.i18n && cfg.i18n.toggleFailed) || 'Could not update the notification status.');
            }
        }).fail(function () {
            $box.prop('checked', !enabled);
            window.alert((cfg.i18n && cfg.i18n.toggleFailed) || 'Could not update the notification status.');
        }).always(function () {
            $box.prop('disabled', false);
        });
    });

    if (!$title.length || !$msg.length) {
        return;
    }

    var currentKey = '';

    function fillSamples(text) {
        return String(text).replace(/\[([a-z_]+)\]/g, function (m, tag) {
            return Object.prototype.hasOwnProperty.call(cfg.samples, tag) ? cfg.samples[tag] : m;
        });
    }

    function updatePreview() {
        var title = $.trim($title.val());
        var body = $.trim($msg.val());
        $('#wpem-push-preview-title').text(title ? fillSamples(title) : cfg.i18n.emptyTitle).toggleClass('is-empty', !title);
        $('#wpem-push-preview-body').text(body ? fillSamples(body) : cfg.i18n.emptyBody).toggleClass('is-empty', !body);
    }

    function updateCounters() {
        $('.wpem-push-counter').each(function () {
            var $input = $('#' + $(this).data('for'));
            var max = parseInt($input.attr('maxlength'), 10) || 0;
            $(this).text($input.val().length + (max ? ' / ' + max : ''));
        });
    }

    function insertTag(tag) {
        var el = $msg.get(0);
        var text = '[' + tag + ']';
        var start = el.selectionStart;
        var end = el.selectionEnd;
        var val = $msg.val();
        if (typeof start !== 'number') {
            start = end = val.length;
        }
        $msg.val(val.slice(0, start) + text + val.slice(end));
        el.focus();
        el.selectionStart = el.selectionEnd = start + text.length;
        $msg.trigger('input');
    }

    function renderEvent(key, isFirstRender) {
        var event = cfg.events[key];
        var $tags = $('#wpem-push-tags').empty();
        var $info = $('#wpem-push-eventinfo');

        if (!event) {
            $info.prop('hidden', true);
            $('<span class="wpem-push-muted"></span>').text(cfg.i18n.pickEvent).appendTo($tags);
            currentKey = '';
            return;
        }

        $.each(event.tags, function (i, t) {
            $('<button type="button" class="wpem-push-tag-btn"></button>')
                .text('[' + t.tag + ']')
                .attr('title', t.label)
                .on('click', function () { insertTag(t.tag); })
                .appendTo($tags);
        });

        $('#wpem-push-eventinfo-desc').text(event.description);
        $('#wpem-push-eventinfo-recipient').text(event.recipient);
        var noScreen = event.screen === 'null';
        $('#wpem-push-eventinfo-screen')
            .text(noScreen ? cfg.i18n.noScreen : event.screen)
            .toggleClass('wpem-push-pill-muted', noScreen)
            .toggleClass('wpem-push-pill-screen', !noScreen);
        $info.prop('hidden', false);

        // Pre-fill the default text while the fields are empty or still hold the previous event's default.
        var prev = cfg.events[currentKey];
        var titleVal = $.trim($title.val());
        var msgVal = $.trim($msg.val());
        if (!titleVal || (prev && titleVal === prev.default_title)) {
            $title.val(event.default_title);
        }
        if (!msgVal || (prev && msgVal === prev.default_message)) {
            $msg.val(event.default_message);
        }
        currentKey = key;
    }

    // App name / logo in the preview.
    $('#wpem-push-preview-app').text(cfg.appName || '');
    $('#wpem-push-preview-time').text(cfg.i18n.now || '');
    if (cfg.appLogo) {
        $('#wpem-push-preview-logo').css('background-image', 'url("' + cfg.appLogo + '")').addClass('has-logo');
    }

    $event.on('change', function () {
        renderEvent($(this).val(), false);
        updatePreview();
        updateCounters();
    });
    $title.add($msg).on('input', function () {
        updatePreview();
        updateCounters();
    });

    // Edit screen: the event is fixed (disabled select), its key is in the hidden input.
    var fixed = $('input[name="notification_event"][type="hidden"]').val();
    var startKey = fixed || $event.val();
    renderEvent(startKey, true);
    updatePreview();
    updateCounters();
})(jQuery);
