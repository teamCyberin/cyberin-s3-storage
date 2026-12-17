jQuery(function ($) {
    'use strict';

    var t = cybs3.i18n;

    function call(action, data) {
        return $.ajax({
            url: cybs3.ajaxUrl,
            method: 'POST',
            data: $.extend({ action: 'cybs3_' + action, nonce: cybs3.nonce }, data)
        }).then(function (r) {
            if (r && r.success) {
                return r.data || {};
            }
            return $.Deferred().reject((r && r.data) || { message: t.failed });
        }, function () {
            return $.Deferred().reject({ message: t.failed, network: true });
        });
    }

    function message($el, text, ok) {
        $el.text(text || '').prop('hidden', !text).toggleClass('is-ok', !!ok).toggleClass('is-error', !ok);
    }

    function busy($buttons, on) {
        $buttons.prop('disabled', on);
        $buttons.first().toggleClass('cybs3-busy', on);
    }

    /* ---- connect ------------------------------------------------------- */

    var $connect = $('#cybs3-connect');
    if ($connect.length) {
        var $msg = $('#cybs3-connect-message');
        var $bucket = $('#cybs3-bucket');
        var request = 0; // only the answer for the bucket chosen last counts

        var step = function (name) {
            $connect.find('[data-step]').each(function () {
                $(this).prop('hidden', $(this).data('step') !== name);
            });
        };

        var failed = function (e) {
            if (e.signIn) {
                step('login');
            }
            message($msg, e.message, false);
        };

        var loadKeys = function () {
            var id = $bucket.val();
            var mine = ++request;
            $('#cybs3-key-box').prop('hidden', true);
            message($msg, '');
            if (!id) {
                return;
            }
            $bucket.addClass('cybs3-busy');
            call('keys', { bucket: id }).then(function (d) {
                if (mine !== request) {
                    return;
                }
                var $key = $('#cybs3-key').empty();
                d.keys.forEach(function (k) {
                    $('<option>').val(k.id).text(k.name + ' (' + k.hint + ')').appendTo($key);
                });
                var any = d.keys.length > 0;
                $('#cybs3-key-text').text(any ? t.hasKey : t.noKey);
                $('#cybs3-key-choice').prop('hidden', d.keys.length < 2);
                $('#cybs3-use-key').prop('hidden', !any);
                $('#cybs3-create-key').toggleClass('button-primary', !any);
                $('#cybs3-key-box').prop('hidden', false);
            }, function (e) {
                if (mine === request) {
                    failed(e);
                }
            }).always(function () {
                if (mine === request) {
                    $bucket.removeClass('cybs3-busy');
                }
            });
        };

        var showBuckets = function (d) {
            $('#cybs3-account').text(d.account);
            $bucket.empty();
            d.buckets.forEach(function (b) {
                $('<option>').val(b.id).prop('disabled', b.suspended)
                    .text(b.bucket + ' (' + b.region.toUpperCase() + ')' + (b.suspended ? ' - ' + t.suspended : ''))
                    .appendTo($bucket);
            });
            $bucket.val($bucket.find('option:not(:disabled)').first().val() || null);
            $('#cybs3-has-buckets').prop('hidden', !d.buckets.length);
            $('#cybs3-no-buckets').prop('hidden', d.buckets.length > 0);
            step('bucket');
            loadKeys();
        };

        $('#cybs3-login').on('submit', function (e) {
            e.preventDefault();
            var $b = $(this).find('button');
            busy($b, true);
            message($msg, '');
            call('login', { email: $('#cybs3-email').val(), password: $('#cybs3-password').val() })
                .then(showBuckets, failed)
                .always(function () {
                    $('#cybs3-password').val('');
                    busy($b, false);
                });
        });

        $bucket.on('change', loadKeys);

        $('#cybs3-refresh').on('click', function () {
            var $b = $(this);
            busy($b, true);
            message($msg, '');
            call('buckets').then(showBuckets, failed).always(function () { busy($b, false); });
        });

        $('#cybs3-logout').on('click', function () {
            request++;
            call('logout');
            message($msg, '');
            step('login');
        });

        var connect = function ($b, key) {
            var $all = $b.add('#cybs3-use-key, #cybs3-create-key, #cybs3-bucket, #cybs3-key, #cybs3-refresh');
            $all.prop('disabled', true);
            $b.addClass('cybs3-busy');
            message($msg, '');
            call('connect', { bucket: $bucket.val(), key: key }).then(function () {
                window.location.reload();
            }, function (e) {
                $all.prop('disabled', false);
                $b.removeClass('cybs3-busy');
                failed(e);
            });
        };
        $('#cybs3-use-key').on('click', function () { connect($(this), $('#cybs3-key').val()); });
        $('#cybs3-create-key').on('click', function () { connect($(this), 0); });

        if (cybs3.signedIn) {
            $('#cybs3-login button').prop('disabled', true);
            call('buckets').then(showBuckets, failed).always(function () {
                $('#cybs3-login button').prop('disabled', false);
            });
        }
    }

    /* ---- connection card ----------------------------------------------- */

    $('#cybs3-test').on('click', function () {
        var $b = $(this);
        var $m = $('#cybs3-connection-message');
        busy($b, true);
        message($m, '');
        call('test').then(function (d) { message($m, d.message, true); }, function (e) { message($m, e.message, false); })
            .always(function () { busy($b, false); });
    });
    $('#cybs3-disconnect, #cybs3-disconnect-no').on('click', function () {
        $('#cybs3-disconnect-ask').prop('hidden', this.id === 'cybs3-disconnect-no');
    });
    $('#cybs3-disconnect-yes').on('click', function () {
        var $b = $(this);
        busy($b, true);
        call('disconnect').then(function () {
            window.location.reload();
        }, function (e) {
            busy($b, false);
            message($('#cybs3-connection-message'), e.message, false);
        });
    });

    /* ---- storage used -------------------------------------------------- */

    var $usage = $('#cybs3-usage');
    var counting = false;

    function count(restart) {
        var $b = $('#cybs3-recount');
        var $progress = $('#cybs3-usage-progress');
        var $m = $('#cybs3-usage-message');
        if (restart && counting) {
            return;
        }
        if (restart) {
            counting = true;
            busy($b, true);
            message($m, '');
            $progress.text(t.counting.replace('%s', '0')).prop('hidden', false);
        }
        call('usage', { restart: restart ? 1 : 0 }).then(function (d) {
            if (!d.done) {
                $progress.text(t.counting.replace('%s', d.counted));
                count(false);
                return;
            }
            $usage.find('[data-usage]').each(function () {
                $(this).text(d.usage[$(this).data('usage')]);
            });
            $usage.attr('data-level', d.usage.level);
            $('#cybs3-usage-bar').css('width', d.usage.percent + '%');
            $('#cybs3-usage-known').prop('hidden', false);
            finished();
        }, function (e) {
            message($m, e.message, false);
            finished();
        });
        function finished() {
            counting = false;
            busy($b, false);
            $progress.prop('hidden', true);
        }
    }

    $('#cybs3-recount').on('click', function () { count(true); });
    if ($usage.data('stale')) {
        count(true);
    }

    /* ---- backups ------------------------------------------------------- */

    var $backups = $('#cybs3-backups');
    var chosen = null; // the backup a question is open for

    function closeQuestions() {
        $('#cybs3-restore-ask, #cybs3-delete-ask').prop('hidden', true);
    }

    function ask($box, backup) {
        closeQuestions();
        chosen = backup;
        $('#cybs3-trust').prop('checked', false);
        $box.find('[data-backup-date]').text(backup.date);
        $box.prop('hidden', false).find('button').first().trigger('focus');
    }

    function backupFailed(e) {
        message($('#cybs3-backup-message'), e.message, false);
    }

    function link(text, click) {
        return $('<button type="button" class="button-link">').text(text).on('click', click);
    }

    function listBackups() {
        return call('backup_list').then(function (d) {
            $backups.empty();
            if (!d.backups.length) {
                $('<li>').text(t.noBackups).appendTo($backups);
            }
            d.backups.forEach(function (b) {
                var $parts = $('<ul hidden>');
                b.parts.forEach(function (p) {
                    $('<li>').append(link(p.name + ' (' + p.size + ')', function () {
                        call('backup_link', { id: b.id, part: p.name }).then(function (r) { window.location.href = r.url; }, backupFailed);
                    })).appendTo($parts);
                });
                $('<li>').append(
                    $('<strong>').text(b.date),
                    $('<span>').text(b.size),
                    $('<span class="cybs3-links">').append(
                        link(t.download, function () { $parts.prop('hidden', !$parts.prop('hidden')); }),
                        link(t.restore, function () { ask($('#cybs3-restore-ask'), b); }),
                        link(t['delete'], function () { ask($('#cybs3-delete-ask'), b); }).addClass('cybs3-danger')
                    ),
                    $parts
                ).appendTo($backups);
            });
        }, backupFailed);
    }

    function showBackup(state) {
        var run = state.running;
        $('#cybs3-backup-run').prop('hidden', !run);
        $('#cybs3-backup-start, #cybs3-restore-yes').prop('disabled', !!run);
        if (run) {
            message($('#cybs3-backup-message'), '');
            $('#cybs3-backup-bar').css('width', run.percent + '%');
            $('#cybs3-backup-text').text(run.text);
            $('#cybs3-backup-cancel').prop('hidden', !run.cancel);
        } else if (state.last) {
            message($('#cybs3-backup-message'), state.last.text, state.last.ok);
        }
    }

    function watchBackup(failures) {
        window.setTimeout(function () {
            call('backup_status').then(function (state) {
                showBackup(state);
                if (state.running) {
                    watchBackup(0);
                } else {
                    listBackups();
                    count(true);
                }
            }, function () {
                if (failures < 5) {
                    watchBackup(failures + 1);
                    return;
                }
                $('#cybs3-backup-run').prop('hidden', true);
                message($('#cybs3-backup-message'), t.reload, false);
            });
        }, 2000);
    }

    function startJob(action, data, $b) {
        busy($b, true);
        closeQuestions();
        call(action, data).then(function (state) {
            busy($b, false);
            showBackup(state);
            watchBackup(0);
        }, function (e) {
            busy($b, false);
            backupFailed(e);
        });
    }

    if ($backups.length) {
        listBackups();
        showBackup(cybs3.backup);
        if (cybs3.backup.running) {
            watchBackup(0);
        }
        $('#cybs3-backup-start').on('click', function () { startJob('backup_start', {}, $(this)); });
        $('#cybs3-restore-yes').on('click', function () {
            startJob('backup_restore', { id: chosen.id, what: $('#cybs3-restore-what').val(), trust: $('#cybs3-trust').is(':checked') ? 1 : 0 }, $(this));
        });
        $('#cybs3-backup-cancel').on('click', function () {
            var $b = $(this);
            busy($b, true);
            call('backup_cancel').always(function () { busy($b, false); });
        });
        $('#cybs3-delete-yes').on('click', function () {
            var $b = $(this);
            busy($b, true);
            call('backup_delete', { id: chosen.id }).then(listBackups, backupFailed).always(function () {
                busy($b, false);
                closeQuestions();
                count(true);
            });
        });
        $('[data-close]').on('click', closeQuestions);
        $('#cybs3-backup-settings').on('submit', function (e) {
            e.preventDefault();
            var $b = $(this).find('button');
            var $m = $('#cybs3-backup-settings-message');
            busy($b, true);
            message($m, '');
            call('backup_save', {
                schedule: $('#cybs3-schedule').val(),
                keep: $('#cybs3-keep').val(),
                uploads: $('#cybs3-backup-uploads').is(':checked') ? 1 : 0
            }).then(function (d) { message($m, d.message, true); }, function (err) { message($m, err.message, false); })
                .always(function () { busy($b, false); });
        });
    }

    /* ---- settings ------------------------------------------------------ */

    $('#cybs3-settings').on('submit', function (e) {
        e.preventDefault();
        var $b = $(this).find('button');
        var $m = $('#cybs3-settings-message');
        busy($b, true);
        message($m, '');
        call('save', {
            cdn_url: $('#cybs3-cdn').val(),
            path_prefix: $('#cybs3-prefix').val(),
            cache_control: $('#cybs3-cache').val(),
            remove_local_files: $('#cybs3-remove').is(':checked') ? 1 : 0
        }).then(function (d) { message($m, d.message, true); }, function (err) { message($m, err.message, false); })
            .always(function () { busy($b, false); });
    });

    /* ---- jobs ---------------------------------------------------------- */

    function fill(text, a, b, c) {
        return text.replace('%1$s', a).replace('%2$s', b).replace('%3$s', c);
    }

    $('[data-job]').on('click', function () {
        var $b = $(this);
        var $all = $('[data-job]');
        var job = $b.data('job');
        var offloaded = parseInt($('#cybs3-offloaded').text(), 10);
        var total = job === 'offload' ? parseInt($('#cybs3-total').text(), 10) - offloaded : offloaded;
        var state = { cursor: 0, visited: 0, changed: 0, problems: 0, retries: 0 };

        $all.prop('disabled', true);
        $b.addClass('cybs3-busy');
        $('#cybs3-run').prop('hidden', false);
        $('#cybs3-run-errors').empty();
        $('#cybs3-run-bar').css('width', '0');
        $('#cybs3-run-text').text(fill(t.progress, 0, total));

        function stop(text) {
            $all.prop('disabled', false);
            $b.removeClass('cybs3-busy');
            $('#cybs3-run-text').text(text);
        }

        function next() {
            call('batch', { job: job, cursor: state.cursor }).then(function (d) {
                state.retries = 0;
                state.cursor = d.cursor;
                state.visited += d.visited;
                state.changed += d.changed;
                state.problems += d.errors.length;
                d.errors.forEach(function (e) {
                    $('<li>').append($('<strong>').text(e.title)).append(document.createTextNode(': ' + e.error)).appendTo('#cybs3-run-errors');
                });
                $('#cybs3-offloaded').text(d.counts.offloaded);
                $('#cybs3-total').text(d.counts.total);
                $('#cybs3-bar').css('width', (d.counts.total ? Math.floor(d.counts.offloaded * 100 / d.counts.total) : 0) + '%');
                if (d.done) {
                    $('#cybs3-run-bar').css('width', '100%');
                    stop(fill(t.finished, state.visited, state.changed, state.problems));
                    if (state.changed && job !== 'restore') {
                        count(true);
                    }
                    return;
                }
                $('#cybs3-run-bar').css('width', Math.min(100, total ? state.visited * 100 / total : 0) + '%');
                $('#cybs3-run-text').text(fill(t.progress, state.visited, total));
                next();
            }, function (e) {
                if (e.network && ++state.retries <= 5) {
                    $('#cybs3-run-text').text(t.retry);
                    window.setTimeout(next, 3000);
                    return;
                }
                stop(e.network ? t.stopped : e.message);
            });
        }
        next();
    });
});
