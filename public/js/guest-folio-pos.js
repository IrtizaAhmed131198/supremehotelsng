(function ($) {
    'use strict';
    $(function () {
        var box = $('#pos_guest_account');
        if (!box.length) return;
        var selector = $('#guest_stay_selector'), settingCustomer = false;
        var selectedContact = String($('#default_customer_id').val() || '');
        function clear() {
            $('#pos_hms_booking_id, #pos_hms_room_id').val('');
            $('#pos_guest_folio_link').addClass('hide').attr('href', '#');
        }
        function reset() {
            selector.val(null).trigger('change.select2');
            clear();
        }
        function prepare() {
            // The visible selection is authoritative; stale hidden IDs must not tag a walk-in sale.
            if (!selector.val()) { clear(); return true; }
            if (String($('#customer_id').val() || '') !== selectedContact) {
                if (window.toastr) window.toastr.error('Select the guest / room again so the customer matches this stay.');
                return false;
            }
            var identity = String(selector.val()).split(':');
            if (identity.length !== 2 || !identity.every(function (id) { return /^[1-9][0-9]*$/.test(id); })) {
                if (window.toastr) window.toastr.error('Select a valid guest / room before saving.');
                return false;
            }
            $('#pos_hms_booking_id').val(identity[0]);
            $('#pos_hms_room_id').val(identity[1]);
            return true;
        }
        window.guestFolioPos = {prepare: prepare, reset: reset};
        selector.select2({
            placeholder: 'Search guest name or assigned room', allowClear: true,
            ajax: {url: box.data('search-url'), dataType: 'json', delay: 250,
                data: function (params) { return {q: params.term || ''}; },
                processResults: function (data) { return data; }
            }
        }).on('select2:select', function (event) {
            var guest = event.params.data;
            $('#pos_hms_booking_id').val(guest.booking_id);
            $('#pos_hms_room_id').val(guest.room_id);
            $('#pos_guest_folio_link').removeClass('hide').attr('href', guest.folio_url);
            settingCustomer = true;
            selectedContact = String(guest.contact_id);
            var customer = $('#customer_id');
            if (!customer.find('option').filter(function () { return this.value === selectedContact; }).length) {
                customer.append(new Option(guest.name, guest.contact_id, false, false));
            }
            customer.val(guest.contact_id).trigger('change');
            settingCustomer = false;
            // Use the native customer snapshot for terms, balance, prices and offline caching.
            $.getJSON(box.data('customer-url'), {q: guest.name}).done(function (customers) {
                if (String(customer.val()) !== String(guest.contact_id)) return;
                var exact = customers.find(function (entry) { return String(entry.id) === String(guest.contact_id); });
                if (exact) customer.trigger({type: 'select2:select', params: {data: exact}});
            });
        }).on('select2:clear select2:unselect', reset).on('change.guestFolio', function () {
            if (!selector.val()) clear();
        });
        $('#customer_id').on('change.guestFolio', function () {
            if (!settingCustomer && String($(this).val() || '') !== selectedContact) {
                reset();
            }
        });
        $('#add_pos_sell_form').on('reset', function () {
            reset();
            // Native form reset applies defaults after reset handlers finish.
            setTimeout(function () { if (!selector.val()) clear(); }, 0);
        });
        if (!selector.val()) clear();
    });
})(jQuery);
