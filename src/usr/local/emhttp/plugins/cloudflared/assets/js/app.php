<?php header('Content-Type: application/javascript'); ?>
function getCsrfToken() {
    return window.CLOUDFLARED_CSRF_TOKEN || $('input[name="csrf_token"]').val() || '';
}

function describeAjaxError(jqXHR, prefix, fallback) {
    if (jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.message) {
        return jqXHR.responseJSON.message;
    }
    if (jqXHR && jqXHR.status === 403) {
        return 'Your session security token has expired. Please refresh the page and try again.';
    }
    return prefix + ': ' + (fallback || 'unknown error');
}

function togglePasswordField(inputId, btn) {
    const $input = $('#' + inputId);
    const $btn = $(btn);
    if ($input.attr('type') === 'password') {
        $input.attr('type', 'text');
        $btn.text('Hide');
    } else {
        $input.attr('type', 'password');
        $btn.text('Show');
    }
}

function escapeHtml(text) {
    return $('<div>').text(String(text || '')).html();
}

function isValidReplicaHostname(value) {
    if (!value) {
        return true;
    }
    return /^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/.test(value);
}

function showAlert(type, message) {
    const $alert = $('#cfAlert');
    $alert.removeClass('info success error').addClass(type).text(message).fadeIn(150);
}

function skipWizard() {
    $('#setupWizard').hide();
    $('#settings').fadeIn(150);
}

function disableMetrics() {
    showAlert('info', 'Turning Prometheus Metrics Off...');
    $.post('/plugins/cloudflared/include/ajax/service_handler.php', {
        csrf_token: getCsrfToken(),
        action: 'apply',
        config: {
            TUNNEL_METRICS_ENABLED: 'disabled'
        }
    }, function(response) {
        if (response && response.success) {
            showAlert('success', 'Prometheus Metrics turned Off (loopback-only).');
            setTimeout(function() { window.location.reload(); }, 600);
        } else {
            showAlert('error', (response && response.message) ? response.message : 'Failed to update Metrics setting');
        }
    }, 'json')
    .fail(function(jqXHR, textStatus, errorThrown) {
        showAlert('error', describeAjaxError(jqXHR, 'Request failed', errorThrown || textStatus));
    });
}

function serviceAction(action) {
    const $buttons = $('.quick-actions button');
    $buttons.prop('disabled', true);
    showAlert('info', 'Executing ' + action + '...');
    $.post('/plugins/cloudflared/include/ajax/service_handler.php', {
        csrf_token: getCsrfToken(),
        action: action
    }, function(response) {
        if (response && response.success) {
            showAlert('success', response.message || 'Action completed');
            setTimeout(function() { window.location.reload(); }, 600);
        } else {
            $buttons.prop('disabled', false);
            showAlert('error', (response && response.message) ? response.message : 'Action failed');
        }
    }, 'json')
    .fail(function(jqXHR, textStatus, errorThrown) {
        $buttons.prop('disabled', false);
        showAlert('error', describeAjaxError(jqXHR, 'Request failed', errorThrown || textStatus));
    });
}

function updateAction(action) {
    const $checkBtn = $('#btnCheckUpdate');
    const $runBtn = $('#btnRunUpdate');
    $checkBtn.prop('disabled', true);
    $runBtn.prop('disabled', true);

    const label = action === 'run_update'
        ? 'Checking, downloading, and verifying cloudflared update...'
        : 'Checking GitHub Releases for latest cloudflared version...';
    showAlert('info', label);

    $.post('/plugins/cloudflared/include/ajax/service_handler.php', {
        csrf_token: getCsrfToken(),
        action: action
    }, function(response) {
        $checkBtn.prop('disabled', false);
        $runBtn.prop('disabled', false);

        if (response && response.success) {
            showAlert('success', response.message || 'Update check completed');
            setTimeout(function() { window.location.reload(); }, 1000);
        } else {
            showAlert('error', (response && response.message) ? response.message : 'Update check failed');
        }
    }, 'json')
    .fail(function(jqXHR, textStatus, errorThrown) {
        $checkBtn.prop('disabled', false);
        $runBtn.prop('disabled', false);
        showAlert('error', describeAjaxError(jqXHR, 'Update request failed', errorThrown || textStatus));
    });
}

$(function() {
    $('#cloudflared_wizard').submit(function(event) {
        event.preventDefault();
        const token = $.trim($('#wiz_token').val());
        if (!token) {
            showAlert('error', 'Please paste your Cloudflare Tunnel Token.');
            return;
        }

        const hostname = $.trim($('#wiz_hostname').val());
        if (!isValidReplicaHostname(hostname)) {
            showAlert('error', 'Replica Hostname must be a single word or separated by hyphens (-) using letters and numbers only (e.g. tower or tower-backup).');
            return;
        }

        $('#btnWizardSubmit').prop('disabled', true);
        showAlert('info', 'Saving configuration and starting Cloudflared...');

        const metricsEnabled = $('#wiz_metrics_enabled').val();
        const config = {
            SERVICE: 'enabled',
            TUNNEL_TOKEN: token,
            TUNNEL_REPLICA_HOSTNAME: hostname,
            TUNNEL_METRICS_ENABLED: metricsEnabled,
            TUNNEL_METRICS: $.trim($('#wiz_metrics').val()) || '0.0.0.0:46495',
            TUNNEL_METRICS_CONFLICT: $('#wiz_metrics_conflict').val() || 'disable_temp',
            AUTO_UPDATE: $('#wiz_autoupdate').val(),
            AUTO_UPDATE_SCHEDULE: $('#wiz_schedule').val(),
            AUTO_UPDATE_NOTIFY: 'enabled'
        };

        $.post('/plugins/cloudflared/include/ajax/service_handler.php', {
            csrf_token: getCsrfToken(),
            action: 'apply',
            config: config
        }, function(response) {
            if (response && response.success) {
                showAlert('success', 'Cloudflared is configured and running!');
                setTimeout(function() { window.location.reload(); }, 800);
            } else {
                $('#btnWizardSubmit').prop('disabled', false);
                showAlert('error', (response && response.message) ? response.message : 'Failed to start Cloudflared');
            }
        }, 'json')
        .fail(function(jqXHR, textStatus, errorThrown) {
            $('#btnWizardSubmit').prop('disabled', false);
            showAlert('error', describeAjaxError(jqXHR, 'Setup failed', errorThrown || textStatus));
        });
    });

    $('#cloudflared_settings').submit(function(event) {
        event.preventDefault();
        $('#btnApply').prop('disabled', true);
        showAlert('info', 'Saving configuration and applying changes...');

        let formData = $(this).serializeArray();
        let config = {};
        formData.forEach(function(item) {
            config[item.name] = item.value;
        });

        const settingsHostname = $.trim(config.TUNNEL_REPLICA_HOSTNAME || '');
        if (!isValidReplicaHostname(settingsHostname)) {
            $('#btnApply').prop('disabled', false);
            showAlert('error', 'Replica Hostname must be a single word or separated by hyphens (-) using letters and numbers only (e.g. tower or tower-backup).');
            return;
        }
        config.TUNNEL_REPLICA_HOSTNAME = settingsHostname;

        $.post('/plugins/cloudflared/include/ajax/service_handler.php', {
            csrf_token: getCsrfToken(),
            action: 'apply',
            config: config
        }, function(response) {
            if (response && response.success) {
                showAlert('success', response.message || 'Configuration saved');
                setTimeout(function() { window.location.reload(); }, 600);
            } else {
                $('#btnApply').prop('disabled', false);
                showAlert('error', (response && response.message) ? response.message : 'Failed to apply configuration');
            }
        }, 'json')
        .fail(function(jqXHR, textStatus, errorThrown) {
            $('#btnApply').prop('disabled', false);
            showAlert('error', describeAjaxError(jqXHR, 'Failed to save configuration', errorThrown || textStatus));
        });
    });

    $('#cloudflared_settings input, #cloudflared_settings select').on('input change', function() {
        $('#btnApply').prop('disabled', false);
    });

    const initialState = $('#service_toggle').val() === 'enabled';
    $('#tunnel_settings').toggle(initialState);

    $('#wiz_metrics_enabled').change(function() {
        const enabled = $(this).val() === 'enabled';
        if (enabled) {
            $('#wiz_metrics_port_wrap').slideDown(200);
        } else {
            $('#wiz_metrics_port_wrap').slideUp(200);
        }
    });

    $('#metrics_enabled_toggle').change(function() {
        const enabled = $(this).val() === 'enabled';
        $('.metrics-endpoint-row').toggle(enabled);
        $('#btnApply').prop('disabled', false);
    });

    $('#service_toggle').change(function() {
        const enabled = $(this).val() === 'enabled';
        if (enabled) {
            $('#tunnel_settings').slideDown(250);
        } else {
            $('#tunnel_settings').slideUp(250);
        }
        $('#btnApply').prop('disabled', false);
    });
});

let autoRefreshInterval;

function filterLogs() {
    const query = $.trim($('#logFilter').val() || '').toLowerCase();
    $('#logContent .log-line').each(function() {
        const text = $(this).text().toLowerCase();
        $(this).toggle(!query || text.indexOf(query) !== -1);
    });
}

function refreshLogs() {
    $.get('/plugins/cloudflared/include/ajax/fetch_logs.php')
        .done(function(data) {
            if (data) {
                $('#logContent').html(data);
            } else {
                $('#logContent').html('<div class="log-line">No logs available</div>');
            }
            filterLogs();
        })
        .fail(function(jqXHR, textStatus, errorThrown) {
            const msg = describeAjaxError(jqXHR, 'Failed to fetch logs', errorThrown || textStatus);
            $('#logContent').html('<div class="log-line log-line-error">' + escapeHtml(msg) + '</div>');
        });
}

function clearLogs() {
    if (!window.confirm('Clear all Cloudflared logs?')) {
        return;
    }
    $.post('/plugins/cloudflared/include/ajax/log_clear.php', {
        csrf_token: getCsrfToken()
    })
        .done(function(response) {
            $('#logContent').empty();
            $('#logContent').append('<div class="log-line">' + escapeHtml(response) + '</div>');
        })
        .fail(function(jqXHR, textStatus, errorThrown) {
            const msg = (jqXHR && jqXHR.responseText)
                ? jqXHR.responseText
                : describeAjaxError(jqXHR, 'Failed to clear logs', errorThrown || textStatus);
            showAlert('error', msg);
        });
}

function toggleAutoRefresh() {
    if ($('#autoRefresh').is(':checked')) {
        localStorage.setItem('cloudflared_autorefresh', 'true');
        refreshLogs();
        autoRefreshInterval = setInterval(function() {
            try {
                refreshLogs();
            } catch (error) {
                console.error('Auto-refresh error:', error);
                clearInterval(autoRefreshInterval);
                $('#autoRefresh').prop('checked', false);
            }
        }, 5000);
    } else {
        localStorage.setItem('cloudflared_autorefresh', 'false');
        if (autoRefreshInterval) {
            clearInterval(autoRefreshInterval);
        }
    }
}

$(window).on('unload', function() {
    if (autoRefreshInterval) {
        clearInterval(autoRefreshInterval);
    }
});

$(document).ready(function() {
    if ($('#autoRefresh').length) {
        const autoRefreshEnabled = localStorage.getItem('cloudflared_autorefresh') === 'true';
        $('#autoRefresh').prop('checked', autoRefreshEnabled);
        if (autoRefreshEnabled) {
            toggleAutoRefresh();
        }
    }
});
