(function ($) {
    'use strict';
    $(function () {
        var config = window.hmsBookingsConfig || {}, table;
        function notice(message, success) {
            if (window.toastr) window.toastr[success ? 'success' : 'error'](message, null, {escapeHtml: true});
            else window.alert(message);
        }
        function failure(xhr) {
            var messages = {
                401: 'Please sign in again, then reload this page.',
                403: 'Your account does not have permission for this booking action.',
                419: 'Your session expired. Reload this page before trying again.'
            };
            notice(messages[xhr.status] || (xhr.responseJSON && xhr.responseJSON.message) || config.error || 'Unable to complete the booking action. Please try again.');
        }
        function reload() { if (table) table.ajax.reload(null, false); }
        function modal(url, target, button) {
            if (!url || (button && button.data('hmsBusy'))) return;
            if (button) button.data('hmsBusy', true).attr('aria-busy', 'true');
            $.ajax({url: url, dataType: 'html'}).done(function (html) {
                // Redirected login pages and error documents must never become modals.
                var content = $('<div>').html($.parseHTML(html, document, true));
                if (!content.find('.modal-dialog').length) {
                    notice('The booking form could not load. Reload the page and check your session.');
                    return;
                }
                $(target).html(html).modal('show');
            }).fail(failure).always(function () {
                if (button) button.removeData('hmsBusy').removeAttr('aria-busy');
            });
        }
        function receipt(url, button) {
            if (!url || (button && button.data('hmsBusy'))) return;
            if (button) button.data('hmsBusy', true).attr('aria-busy', 'true');
            $.ajax({url: url, data: {ajax: 1}, dataType: 'json'}).done(function (result) {
                if (!result.html) { notice('No receipt was returned. Please reload and try again.'); return; }
                var frame = document.createElement('iframe');
                frame.title = 'Booking receipt';
                frame.style.cssText = 'position:fixed;bottom:0;right:0;width:0;height:0;border:0';
                var printed = false;
                frame.onload = function () {
                    if (printed) return;
                    printed = true;
                    try { frame.contentWindow.focus(); frame.contentWindow.print(); }
                    catch (error) { notice('Receipt loaded, but printing was blocked by the browser.'); }
                    setTimeout(function () { frame.remove(); }, 60000);
                };
                frame.srcdoc = result.html;
                document.body.appendChild(frame);
            }).fail(failure).always(function () {
                if (button) button.removeData('hmsBusy').removeAttr('aria-busy');
            });
        }
        // Register actions before DataTables: a table/plugin error cannot disable every button.
        $(document).off('.hmsBookings')
            .on('click.hmsBookings', '.btn-modal-checkIn, .btn-modal-change-room, .btn-extend-stay', function (event) {
                event.preventDefault();
                var button = $(this), target = button.hasClass('btn-modal-checkIn') ? '.check_in_out' :
                    (button.hasClass('btn-modal-change-room') ? '.change_room_modal' : '.extend_stay_modal');
                modal(button.attr('href'), target, button);
            })
            .on('click.hmsBookings', '.js-generate-receipt', function (event) {
                event.preventDefault(); receipt($(this).attr('href'), $(this));
            })
            .on('click.hmsBookings', '.btn-delete-booking, .btn-cancel-booking', function (event) {
                event.preventDefault();
                var button = $(this), url = button.attr('data-url');
                if (button.data('hmsBusy')) return;
                if (!url) { notice('Booking action URL is missing. Reload the page.'); return; }
                button.data('hmsBusy', true).attr('aria-busy', 'true');
                var title = (window.LANG && window.LANG.sure) || 'Are you sure?';
                var confirmation = window.swal ? window.swal({title: title, icon: 'warning', buttons: true, dangerMode: true}) : Promise.resolve(window.confirm(title));
                Promise.resolve(confirmation).then(function (confirmed) {
                    if (!confirmed) return;
                    return $.ajax({url: url, method: button.hasClass('btn-delete-booking') ? 'DELETE' : 'POST',
                        dataType: 'json', data: {_token: config.csrf}}).then(function (result) {
                        notice(result.msg || (result.success ? 'Booking updated.' : config.error), !!result.success);
                        if (result.success) reload();
                    }, failure);
                }).catch(function () { notice(config.error); }).then(function () {
                    button.removeData('hmsBusy').removeAttr('aria-busy');
                });
            })
            .on('change.hmsBookings', '#customer_id, #status, #filter_payment_status', reload);

        $('.check_in_out').off('show.bs.modal.hmsBookings').on('show.bs.modal.hmsBookings', function () {
            if (!$.fn.datetimepicker || !window.moment) return;
            var picker = $(this).find('.date_picker'), format = window.moment_date_format + ' ' + window.moment_time_format;
            var date = picker.val() ? window.moment(picker.val(), format) : window.moment();
            picker.datetimepicker({format: format, ignoreReadonly: true, defaultDate: date.isValid() ? date : window.moment(), useCurrent: false});
        });
        try {
            table = $('#bookings_table').DataTable({
                processing: true, serverSide: true, fixedHeader: false,
                ajax: {url: config.indexUrl, data: function (data) {
                    data.customer_id = $('#customer_id').val(); data.status = $('#status').val();
                    data.payment_status = $('#filter_payment_status').val();
                }, error: failure}, aaSorting: [[10, 'desc']],
                columns: [
                    {data: 'ref_no', name: 'ref_no'},
                    {data: 'room_numbers', name: 'room_numbers', orderable: false, searchable: false},
                    {data: 'stay', name: 'stay', orderable: false, searchable: false},
                    {data: 'c_name', name: 'c.name'}, {data: 'status', name: 'status'},
                    {data: 'payment_status', name: 'payment_status'},
                    {data: 'payment_methods', orderable: false, searchable: false},
                    {data: 'final_total', name: 'final_total'}, {data: 'total_paid', name: 'total_paid', searchable: false},
                    {data: 'total_remaining', name: 'total_remaining'}, {data: 'created_at', name: 'created_at'},
                    {data: 'action', name: 'action', orderable: false, searchable: false}
                ]
            });
            window.bookings_table = table; // Existing shared payment handlers reload this table.
        } catch (error) { notice('The booking list could not initialise. Reload the page; if this continues, contact the administrator.'); }
        if (config.autoCheckinUrl) modal(config.autoCheckinUrl, '.check_in_out');
        if (config.autoReceiptUrl) receipt(config.autoReceiptUrl);
    });
})(jQuery);
