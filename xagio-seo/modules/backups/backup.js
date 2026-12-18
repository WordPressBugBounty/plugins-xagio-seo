(function ($) {
    'use strict';

    let dropArea = $('.restore-area');
    let backup_progress = $('.backup-progress');
    let restore_progress = $('.restore-progress');

    let location = $('[name="location"]');
    let frequency = $('[name="frequency"]');
    let copies = $('[name="copies"]');
    let view_remote_backups = $('.view-remote-backups');

    $(document).ready(function () {
        backup.backup();

        if (xagio_backup.backup_speed.grade < 8) {
            xagioModal("Warning", "Your hosting is not powerful enough to handle backups without issues, it received performance grade of " +
                                  xagio_backup.backup_speed.grade +
                                  " / 10. Please contact your hosting provider to upgrade your plan or WordPress settings, or get a <b>FREE</b> migration of this website by switching to our <a href='https://xagiocare.com/' target='_blank'>Xagio Care Hosting</a>.");
        }

        if (xagio_backup.backup_size > 1000) {
            xagioModal("Warning", "Your website is large, backup size could reach up to " + xagio_backup.backup_size +
                                  " Mb in file size. This might create issues during upload with script timeouts, especially if you're using CloudFlare.");
        }
    });

    let backup = {

        backup: function () {
            backup.setupFileSelect();
            backup.setupDragAndDrop();
            backup.restoreBackupFromUrl();
            backup.createBackup();
            backup.downloadBackup();
            backup.removeBackup();
            backup.saveSettings();
            backup.viewRemoteBackups();
            backup.refreshSpeeds();
        },

        refreshSpeeds: function () {
            $(document).on('click', '.check-backup-speed', function (e) {
                e.preventDefault();
                $(this).disable();
                $.post(xagio_data.wp_post, 'action=xagio_check_backup_speed', function (d) {
                    xagioModal("Success", "Your Backup Grade has been refreshed. Reloading this page...");
                    setTimeout(function () {
                        document.location.reload();
                    }, 2000);
                });
            });
            $(document).on('click', '.check-backup-size', function (e) {
                e.preventDefault();
                $(this).disable();
                $.post(xagio_data.wp_post, 'action=xagio_check_backup_size', function (d) {
                    xagioModal("Success", "Your Backup Estimated Size has been refreshed. Reloading this page...");
                    setTimeout(function () {
                        document.location.reload();
                    }, 2000);
                });
            });
        },

        viewRemoteBackups: function () {
            let container = $('.remote-backups');
            view_remote_backups.on('change', function (e) {

                let storage = $(this).val();

                container.html('');
                container.addClass('loading');

                $.post(xagio_data.wp_post, 'action=xagio_get_backups&storage=' + storage, function (d) {

                    container.removeClass('loading');

                    // if d contains files key
                    if (d.files) {

                        $.each(d.files, function (i, file) {
                            let template = $('.backup-template.xagio-hidden').clone(true);
                            template.removeClass('xagio-hidden');

                            // determine backup type
                            let fileType, fileClass;
                            if (file.file.includes('full')) {
                                fileType = 'Full';
                                fileClass = 'full';
                            } else if (file.file.includes('files')) {
                                fileType = 'Files';
                                fileClass = 'files';
                            } else if (file.file.includes('mysql')) {
                                fileType = 'Database';
                                fileClass = 'mysql';
                            }

                            // convert date to this format: March 28 2024 13:33:08
                            let date = new Date(file.date);
                            file.date = date.toLocaleString('en-US', {
                                month : 'long',
                                day   : 'numeric',
                                year  : 'numeric',
                                hour  : 'numeric',
                                minute: 'numeric',
                                second: 'numeric'
                            });

                            template.find('.backup-type').addClass(fileClass).text(fileType);
                            template.find('.backup-name').text(file.date);

                            template.find('.download-remote-backup').attr('data-id', file.id);
                            template.find('.download-remote-backup').attr('data-backup', file.file);
                            template.find('.download-remote-backup').attr('data-storage', storage);

                            template.find('.remove-remote-backup').attr('data-id', file.id);
                            template.find('.remove-remote-backup').attr('data-backup', file.file);
                            template.find('.remove-remote-backup').attr('data-storage', storage);

                            container.append(template);
                        });

                    }
                });
            });

            $(document).on('click', '.download-remote-backup', function (e) {
                e.preventDefault();

                let id = $(this).data('id');
                let backup = $(this).data('backup');
                let storage = $(this).data('storage');

                let button = $(this);
                button.disable();

                $.post(xagio_data.wp_post, 'action=xagio_download_backup&id=' + id + "&backup=" + backup + "&storage=" +
                                           storage, function (d) {
                    button.disable();

                    // if d.status == redirect, open the download link in a new tab, else show a notification
                    if (d.status == 'redirect' || d.status == 'success') {
                        window.open(d.data, '_blank');
                    } else {
                        xagioNotify(d.status == 'success' ? 'success' : 'danger', d.message);
                    }
                });
            });

            $(document).on('click', '.remove-remote-backup', function (e) {
                e.preventDefault();

                let id = $(this).data('id');
                let backup = $(this).data('backup');
                let storage = $(this).data('storage');

                let button = $(this);
                button.disable();

                $.post(xagio_data.wp_post, 'action=xagio_delete_backup&id=' + id + "&backup=" + backup + "&storage=" +
                                           storage, function (d) {
                    button.disable();

                    xagioNotify(d.status == 'success' ? 'success' : 'danger', d.message)

                    if (d.status == 'success') {
                        button.parents('.backup-template').remove();
                    }
                });
            });

            setTimeout(function () {
                view_remote_backups.eq(0).trigger('change');
            }, 1000);
        },

        saveSettings: function () {
            $(document).on('submit', '.backup-amazons3', function (e) {
                e.preventDefault();

                let $this = $(this);
                let button = $this.find('button');

                button.disable('Saving...');

                $.post(xagio_data.wp_post, $this.serialize(), function (d) {
                    button.disable();
                    UIkit.notify(d.message, {
                        pos   : 'bottom-right',
                        status: d.status == 'success' ? 'success' : 'danger'
                    });
                });
            });
            $(document).on('submit', '.save-settings', function (e) {
                e.preventDefault();

                let $this = $(this);
                let button = $this.find('button');

                button.disable('Saving...');

                $.post(xagio_data.wp_post, $this.serialize(), function (d) {
                    button.disable();
                    xagioNotify(d.status == 'success' ? 'success' : 'danger', d.message)
                });
            });

            location.val(location.data('selected'));
            frequency.val(frequency.data('selected'));
            copies.val(copies.data('selected'));
            view_remote_backups.val(view_remote_backups.data('selected'));

        },

        setupFileSelect: function () {
            let fileInput = $('#fileInput');

            // Handle file selection through the link
            $('.restore-area a').on('click', function (e) {
                e.preventDefault();
                fileInput.click();
            });

            // Handle the file input change event
            fileInput.on('change', function () {
                if (this.files.length) {
                    backup.determineRestoreType(this.files[0]);
                    // Clear the input after handling to ensure a file can be reselected
                    $(this).val('');
                }
            });
        },

        setupDragAndDrop: function () {
            dropArea.on('dragover', function (e) {
                e.preventDefault();
                $(this).addClass('drag-over');
            });

            dropArea.on('dragleave', function (e) {
                e.preventDefault();
                $(this).removeClass('drag-over');
            });

            dropArea.on('drop', function (e) {
                e.preventDefault();
                $(this).removeClass('drag-over');
                $(this).addClass('drag-inside');

                let files = e.originalEvent.dataTransfer.files;
                if (files.length) {
                    backup.determineRestoreType(files[0]);
                }
            });
        },

        determineRestoreType: function (file) {
            let fileName = file.name;
            let fileType = fileName.split('.').pop().toLowerCase();

            if (fileType === 'zip') {
                // Check if the ZIP file is a full backup or a file backup
                if (fileName.includes('full')) {
                    // Assume 'full' in filename indicates a full backup
                    backup.restoreFullBackup(file);
                } else if (fileName.includes('files')) {
                    backup.restoreFileBackup(file);
                } else if (fileName.includes('mysql')) {
                    backup.restoreMySQLBackup(file);
                } else {
                    backup.restoreFileBackup(file);
                }
            } else {
                xagioNotify('danger', 'Unsupported file type. Please upload a Xagio backup file.');
            }
        },


        restoreBackupFromUrl: function () {
            $(document).on('click', '.restore-backup', function (e) {
                e.preventDefault();

                let button = $(this);
                let url = button.data('url');

                xagioModal("Are you sure?", "This will restore the selected backup. Continue?", function (yes) {
                    if (yes) {
                        let restore = function (answer) {
                            button.disable();
                            $.post(xagio_data.wp_post, 'action=xagio_restore_backup&url=' + encodeURIComponent(url) + answer, function (d) {
                                button.disable();
                                if (d.status == 'confirm') {
                                    backup.confirmOtherWebsite(d, function (yes) {
                                        if (yes) restore('&confirmed=1');
                                    });
                                    return;
                                }
                                backup.restoreDone(d);
                            }).fail(function () {
                                button.disable();
                                xagioNotify('danger', backup.noAnswer);
                            });
                        };
                        restore('');
                    }
                })
            });
        },

        noAnswer: 'The server did not answer. The restore may still be running: check the website again in a few minutes before you start another one.',

        restoreDone: function (d) {
            xagioNotify(d.status == 'success' ? 'success' : 'danger', xagioEsc(d.message));
            if (d.status == 'success') {
                // The database may have other users and settings now
                setTimeout(function () {
                    // WordPress asks before leaving once it sees that the session is over
                    $(window).off('beforeunload.wp-auth-check');
                    document.location.reload();
                }, 10000);
            }
        },

        // The answer to a backup that may be of another website
        confirmOtherWebsite: function (d, callback) {
            let here = '<b>' + xagioEsc(d.here) + '</b>';
            let message = d.site
                ? 'This is a backup of <b>' + xagioEsc(d.site) + '</b>, but this website is ' + here + '.'
                : 'The backup <b>' + xagioEsc(d.name) + '</b> does not say which website it is of. This website is ' + here + '.';
            message += '<br><br>If you continue, ' + (d.type == 'files'
                ? 'the files of the backup replace those on ' + here + '. The database is not changed. '
                : 'the backup replaces what is on ' + here + ' now, with its users and passwords. ');
            message += 'This cannot be undone. The website keeps its own address, its wp-config.php and its connection to Xagio.';

            let answered = false;
            xagioModal('Backup of another website?', message, function (yes) {
                if (!answered) {
                    answered = true;
                    callback(yes);
                }
            });
        },

        restoreFileBackup: function (file) {
            this.uploadBackup(file, xagio_data.wp_get + '?action=xagio_restore_file_backup');
        },

        restoreMySQLBackup: function (file) {
            this.uploadBackup(file, xagio_data.wp_get + '?action=xagio_restore_mysql_backup');
        },

        restoreFullBackup: function (file) {
            this.uploadBackup(file, xagio_data.wp_get + '?action=xagio_restore_full_backup');
        },

        uploadBackup: function (file, actionUrl) {
            let formData = new FormData();
            formData.append('file', file);
            formData.append('_xagio_nonce', xagio_data.nonce);
            backup.sendRestore(formData, actionUrl);
        },

        sendRestore: function (formData, actionUrl) {

            dropArea.fadeOut('fast', function () {
                restore_progress.fadeIn();
            })

            let progress_bar = restore_progress.find('.xagio-progress');
            let bar = restore_progress.find('.xagio-progress-bar');
            let status = $('.restore-status');

            let finish = function (delay) {
                progress_bar.removeClass('xagio-progress-bar-infinite');
                bar.css('width', '100%');
                setTimeout(function () {
                    restore_progress.fadeOut('fast', function () {
                        dropArea.fadeIn();
                    });
                }, delay);
            };

            $.ajax({
                       url        : actionUrl,
                       type       : 'POST',
                       data       : formData,
                       contentType: false,
                       processData: false,
                       xhr        : function () {
                           let xhr = new window.XMLHttpRequest();
                           xhr.upload.addEventListener('progress', function (e) {
                               if (e.lengthComputable) {
                                   let percent = Math.ceil((e.loaded / e.total) * 100);
                                   bar.css('width', percent + '%').text(percent + '%');
                                   if (percent == 100) {
                                       bar.text(' ');
                                       status.html('<i class="xagio-icon xagio-icon-sync xagio-icon-spin"></i> Restoring...');
                                       progress_bar.addClass('xagio-progress-bar-infinite');
                                   }
                               }
                           }, false);
                           return xhr;
                       },
                       beforeSend : function () {
                           bar.css('width', '0%');
                       },
                       success    : function (response) {
                           if (response.status == 'confirm') {
                               status.html('<i class="xagio-icon xagio-icon-info"></i> Waiting for your answer...');
                               finish(0);
                               backup.confirmOtherWebsite(response, function (yes) {
                                   let answer = new FormData();
                                   answer.append('uploaded', response.uploaded);
                                   answer.append('name', response.name);
                                   answer.append('confirmed', yes ? '1' : '0');
                                   answer.append('_xagio_nonce', xagio_data.nonce);
                                   if (yes) {
                                       backup.sendRestore(answer, actionUrl);
                                   } else {
                                       $.ajax({url: actionUrl, type: 'POST', data: answer, contentType: false, processData: false});
                                   }
                               });
                               return;
                           }
                           let icon = response.status == 'success' ? 'check' : 'close';
                           status.html('<i class="xagio-icon xagio-icon-' + icon + '"></i> ' + xagioEsc(response.message));
                           finish(10000);
                           backup.restoreDone(response);
                       },
                       error      : function () {
                           status.html('<i class="xagio-icon xagio-icon-close"></i> ' + backup.noAnswer);
                           finish(10000);
                           xagioNotify('danger', backup.noAnswer);
                       }
                   });
        },

        removeBackup: function () {
            $(document).on('click', '.remove-backup', function (e) {
                e.preventDefault();
                let name = $(this).data('name');
                let div = $(this).parents('.backup-template');

                xagioModal("Are you sure?", "This will remove this backup. Continue?", function (yes) {
                    if (yes) {
                        $.post(xagio_data.wp_post, 'action=xagio_remove_backup&name=' + name, function (d) {
                            div.fadeOut();
                            xagioNotify('success', 'Backup has been successfully removed!');
                        })
                    }
                })
            });
        },

        downloadBackup: function () {
            $(document).on('click', '.download-backup', function (e) {
                e.preventDefault();
                let url = $(this).data('url');
                $('body').append('<iframe class="xagio-hidden" src="' + url + '"></iframe>');
            });
        },

        createBackup: function () {
            $(document).on('submit', '.create-backup', function (e) {
                e.preventDefault();

                let $this = $(this);
                let button = $this.find('button');

                xagioModal("Are you sure?", "This will create a new backup. Continue?", function (yes) {
                    if (yes) {
                        let destination = $this.find('select[name="destination"]').val();
                        button.disable('Creating...');
                        backup_progress.fadeIn();

                        $.post(xagio_data.wp_post, $this.serialize(), function (d) {
                            button.disable();
                            backup_progress.fadeOut();

                            xagioNotify(d.status == 'success' ? 'success' : 'danger', d.message);

                            if (d.status == 'success' && destination == 'local') {
                                // show a download dialog
                                $('body').append('<iframe class="xagio-hidden" src="' + d.data + '"></iframe>');
                            }

                            if (d.status == 'success') {
                                //document.location.reload();
                            }
                        }).fail(function (xhr) {
                            button.disable();
                            backup_progress.fadeOut();
                            if ([0, 502, 503, 504].indexOf(xhr.status) === -1) {
                                xagioNotify('danger', 'The backup failed: the server answered with an error (' + xhr.status + ').');
                                return;
                            }
                            // A proxy stops waiting after a minute or so, while a large site's backup goes on for longer
                            xagioNotify('warning', 'The server stopped waiting before the backup was finished. It may still be running: reload this page in a few minutes to see it under Restore.', false, 20);
                        });
                    }
                })

            });
        },

    };

})(jQuery);


