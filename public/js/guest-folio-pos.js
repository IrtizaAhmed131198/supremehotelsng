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
        }).on('select2:clear', clear);
        $('#customer_id').on('change.guestFolio', function () {
            if (!settingCustomer && String($(this).val() || '') !== selectedContact) {
                selector.val(null).trigger('change.select2'); clear();
            }
        });
        $('#add_pos_sell_form').on('reset', function () {
            selector.val(null).trigger('change.select2'); clear();
        });
    });
})(jQuery);
