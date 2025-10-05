(function ($) {
    // --- UI helpers ---
    function renderRulesList(list) {
        const $list = jQuery('#rr_rules_list');
        $list.empty();

        if (!Array.isArray(list) || list.length === 0) {
            $list.append('<div class="rr-empty">No rules for this date</div>');
            return;
        }

        list.forEach((rule, idx) => {
            const from = (rule.from || '').slice(0, 5);
            const to = (rule.to || '').slice(0, 5);
            const type = (rule.type || '').trim();        // "fixed" | "percent" | ""
            const amount = (rule.amount != null ? rule.amount : '');
            const block = !!rule.block;

            const badges = [];
            if (block) badges.push('<span class="rr-badge">blocked</span>');
            if (type) badges.push('<span class="rr-badge">' + type + ': ' + amount + '</span>');

            $list.append(
                '<div class="rr-rule-item" data-idx="' + idx + '">' +
                '<div><strong>' + from + '–' + to + '</strong> ' + badges.join(' ') + '</div>' +
                '<div class="rr-rule-actions">' +
                '<button type="button" class="button button-small rr-del-rule" data-idx="' + idx + '">Delete</button>' +
                '</div>' +
                '</div>'
            );
        });
    }
    function redrawModifiedList(hours, prices) {
        const $list = $('#rr_modified_list').empty();
        const keys = new Set([...Object.keys(hours || {}), ...Object.keys(prices || {})]);
        const dates = Array.from(keys).sort();
        if (!dates.length) { $list.append('<div class="rr-empty">—</div>'); return; }

        dates.forEach(function (dt) {
            const hRaw = (hours || {})[dt];
            const pRaw = (prices || {})[dt];

            const isHoursTomb = (hRaw === null);
            const isPricesTomb = (pRaw === null);
            const h = (hRaw && typeof hRaw === 'object') ? hRaw : {};   // null/undefined -> {}
            const p = (pRaw && typeof pRaw === 'object') ? pRaw : pRaw; // keep array or object

            const badges = [];
            if (isHoursTomb || isPricesTomb) {
                badges.push('<span class="rr-badge">to delete</span>');
            } else {
                if (h) {
                    if (h.closed) { badges.push('<span class="rr-badge">Closed</span>'); }
                    if (h.start || h.end) { badges.push('<span class="rr-badge">' + (h.start || '—') + '–' + (h.end || '—') + '</span>'); }
                }
                if (Array.isArray(p) && p.length) {
                    badges.push('<span class="rr-badge">' + p.length + ' rule(s)</span>');
                } else if (p && p.price_type) {
                    badges.push('<span class="rr-badge">' + p.price_type + ': ' + (p.amount || 0) + '</span>');
                }
            }

            $list.append(
                '<div class="rr-list-item" data-date="' + dt + '">' +
                '<div><strong>' + dt + '</strong> ' + badges.join(' ') + '</div>' +
                '<div class="rr-actions">' +
                '<button type="button" class="button rr-edit" data-date="' + dt + '">Edit</button>' +
                '<button type="button" class="button rr-del" data-date="' + dt + '">Remove</button>' +
                '</div>' +
                '</div>'
            );
        });
    }

    function updateHidden(hours, prices) {
        $('#rr_day_hours_json').val(JSON.stringify(hours || {}));
        $('#rr_day_prices_json').val(JSON.stringify(prices || {}));
    }

    function ensureDateSelected() {
        var dt = $('#rr_selected_date').val();
        if (dt) return dt;
        var inst = $('#rr-datepicker').datepicker('getDate');
        if (inst) {
            var y = inst.getFullYear(), m = ('0' + (inst.getMonth() + 1)).slice(-2), d = ('0' + inst.getDate()).slice(-2);
            dt = y + '-' + m + '-' + d;
            $('#rr_selected_date').val(dt);
            return dt;
        }
        alert('Please click a date in the calendar first.');
        return null;
    }

    $(document).on('click', '.rr-del-rule', function(){
        const idx = parseInt(this.getAttribute('data-idx'), 10);
        const dt  = (window.rrSelectedDate || '').slice(0,10);   // whatever you use for the selected date
        if (!dt) return;

        // prices should be your in-memory map { 'YYYY-MM-DD': [ {from,to,type,amount,block}, ... ] }
        const list = Array.isArray(window.prices && window.prices[dt]) ? window.prices[dt] : [];
        if (idx >= 0 && idx < list.length) {
            list.splice(idx, 1);
            window.prices[dt] = list.length ? list : null;
            renderRulesList(list);

            // persist to hidden inputs (assuming you already have this helper)
            if (typeof updateHidden === 'function') {
            updateHidden(window.hours || {}, window.prices || {});
            }
        }
        });

    $(function () {
        if (typeof window.RR_HALL_DAYDATA === 'undefined') return;

        var hours = window.RR_HALL_DAYDATA.hours;
        var prices = window.RR_HALL_DAYDATA.prices;
        // normalize initial payload
        if (!hours || typeof hours !== 'object') hours = {};
        if (!prices || typeof prices !== 'object') prices = {};

        // Datepicker
        $('#rr-datepicker').datepicker({
            dateFormat: 'yy-mm-dd',
            onSelect: function (dateText) {
                $('#rr_selected_date').val(dateText);

                // HOURS UI (treat null as empty)
                var h = hours[dateText];
                if (h === null) h = {};
                h = h || {};
                $('#rr_closed').prop('checked', !!h.closed);
                $('#rr_open_time').val(h.start || '');
                $('#rr_close_time').val(h.end || '');

                // PRICE UI
                var p = prices[dateText];
                if (Array.isArray(p)) {
                    $('#rr_price_type').val('');
                    $('#rr_price_amount').val('');
                    renderRulesList(p);
                } else if (p && typeof p === 'object') {
                    $('#rr_price_type').val(p.price_type || '');
                    $('#rr_price_amount').val(p.amount || '');
                    renderRulesList([]);
                } else {
                    $('#rr_price_type').val('');
                    $('#rr_price_amount').val('');
                    renderRulesList([]);
                }
            }
        });

        // Save date (hours + day-wide price unless rules exist)
        $('#rr_save_date').on('click', function () {
            var dt = ensureDateSelected();
            if (!dt) return;

            // HOURS pack
            var closed = $('#rr_closed').is(':checked');
            var start = $('#rr_open_time').val().trim();
            var end = $('#rr_close_time').val().trim();

            if (closed || start || end) {
                hours[dt] = { closed: closed ? 1 : 0 };
                if (start) hours[dt].start = start;
                if (end) hours[dt].end = end;
            } else {
                // no tombstone here: just remove from the posted delta
                delete hours[dt];
            }

            // PRICE pack (day-wide) — only if no rules array for this date
            var existing = prices[dt];
            if (!Array.isArray(existing) || existing.length === 0) {
                var pt = ($('#rr_price_type').val() || '').trim();
                var am = parseFloat($('#rr_price_amount').val() || '0');
                var dayBlock = $('#rr_block_day').is(':checked');

                var obj = {};
                if (pt) { obj.price_type = pt; obj.amount = isNaN(am) ? 0 : am; }
                if (dayBlock) obj.block_day = 1;

                prices[dt] = (Object.keys(obj).length ? obj : null);
            }


            updateHidden(hours, prices);
            redrawModifiedList(hours, prices);
        });

        // Clear/remove for this date -> tombstone BOTH maps
        $('#rr_remove_date').on('click', function () {
            var dt = ensureDateSelected();
            if (!dt) return;
            hours[dt] = null; // tombstone hours
            prices[dt] = null; // tombstone prices

            $('#rr_closed').prop('checked', false);
            $('#rr_open_time').val('');
            $('#rr_close_time').val('');
            $('#rr_price_type').val('');
            $('#rr_price_amount').val('');
            renderRulesList([]);
            updateHidden(hours, prices);
            redrawModifiedList(hours, prices);
        });

        // Quick sync (hours/day-wide price)
        $('#rr_closed, #rr_open_time, #rr_close_time, #rr_price_type, #rr_price_amount')
            .on('change input', function () {
                var dt = $('#rr_selected_date').val();
                if (!dt) return;

                var closed = $('#rr_closed').is(':checked');
                var start = $('#rr_open_time').val().trim();
                var end = $('#rr_close_time').val().trim();

                if (closed || start || end) {
                    hours[dt] = { closed: closed ? 1 : 0 };
                    if (start) hours[dt].start = start;
                    if (end) hours[dt].end = end;
                } else { delete hours[dt]; }

                var existing = prices[dt];
                if (!Array.isArray(existing) || existing.length === 0) {
                    var pt = $('#rr_price_type').val();
                    var amt = $('#rr_price_amount').val();
                    if (pt) {
                        prices[dt] = { price_type: pt, amount: parseFloat(amt || 0) };
                    } else if (!Array.isArray(existing)) {
                        delete prices[dt];
                    }
                }

                updateHidden(hours, prices);
            });

        // RULES: add
        $('#rr_add_rule').on('click', function () {
            var dt = ensureDateSelected();
            if (!dt) return;

            var from = ($('#rr_rule_from').val() || '').slice(0, 5);
            var to = ($('#rr_rule_to').val() || '').slice(0, 5);
            var type = ($('#rr_rule_type').val() || '').trim();
            var amt = parseFloat($('#rr_rule_amount').val() || '0');
            var blk = $('#rr_rule_block').is(':checked');

            if (!from || !to) return alert('Set From/To');

            var list = prices[dt];
            if (!Array.isArray(list)) list = [];
            var row = { from: from, to: to };
            if (type) { row.type = type; row.amount = isNaN(amt) ? 0 : amt; }
            if (blk) { row.block = 1; }
            list.push(row);

            prices[dt] = list;

            // reset small inputs
            $('#rr_rule_from').val('');
            $('#rr_rule_to').val('');
            $('#rr_rule_amount').val('');
            $('#rr_rule_block').prop('checked', false);

            renderRulesList(list);
            updateHidden(hours, prices);
            redrawModifiedList(hours, prices);
        });


        // RULES: remove (with tombstone if last)
        $('#rr_rules_list').on('click', '.rr-rule-del', function () {
            var dt = ensureDateSelected();
            if (!dt) return;
            var idx = parseInt($(this).data('idx'), 10);
            var list = prices[dt];
            if (Array.isArray(list)) {
                list.splice(idx, 1);
                if (list.length === 0) {
                    prices[dt] = null; // explicit deletion
                    renderRulesList([]);
                } else {
                    prices[dt] = list;
                    renderRulesList(list);
                }
                updateHidden(hours, prices);
                redrawModifiedList(hours, prices);
            }
        });

        // Edit from modified list
        $('#rr_modified_list')
            .on('click', '.rr-edit', function () {
                var dt = $(this).data('date');
                $('#rr_selected_date').val(dt);

                var h = hours[dt];
                if (h === null) h = {};
                h = h || {};
                $('#rr_closed').prop('checked', !!h.closed);
                $('#rr_open_time').val(h.start || '');
                $('#rr_close_time').val(h.end || '');

                var p = prices[dt];
                if (Array.isArray(p)) {
                    $('#rr_price_type').val('');
                    $('#rr_price_amount').val('');
                    renderRulesList(p);
                } else if (p && typeof p === 'object') {
                    $('#rr_price_type').val(p.price_type || '');
                    $('#rr_price_amount').val(p.amount || '');
                    renderRulesList([]);
                } else {
                    $('#rr_price_type').val(''); $('#rr_price_amount').val('');
                    renderRulesList([]);
                }
            })
            .on('click', '.rr-del', function () {
                var dt = $(this).data('date');
                // tombstone BOTH maps here too
                hours[dt] = null;
                prices[dt] = null;
                updateHidden(hours, prices);
                redrawModifiedList(hours, prices);
                if ($('#rr_selected_date').val() === dt) {
                    $('#rr_closed').prop('checked', false);
                    $('#rr_open_time').val(''); $('#rr_close_time').val('');
                    $('#rr_price_type').val(''); $('#rr_price_amount').val('');
                    renderRulesList([]);
                }
            });

        // Write JSON before Update/Publish
        $('#post').on('submit', function () {
            updateHidden(hours, prices);
            console.log('POST prices len=', ($('#rr_day_prices_json').val() || '').length);
        });

        // Initial render
        redrawModifiedList(hours, prices);
        updateHidden(hours, prices);
    });
})(jQuery);