(function($){

  function toInt(v,d){ v=parseInt(v,10); return isNaN(v)?d:v; }
  function t2n(t){
    if (!t || typeof t !== 'string') return NaN;
    t = t.trim().slice(0,5);
    var h = parseInt(t.slice(0,2),10), m = parseInt(t.slice(3,5),10);
    return (isNaN(h)||isNaN(m)) ? NaN : (h*60+m);
  }
  function n2t(n){ if (isNaN(n)) return ''; n=Math.max(0,n|0); return ('0'+Math.floor(n/60)).slice(-2)+':'+('0'+(n%60)).slice(-2); }
 function overlaps(aF, aT, bF, bT){
  const af=t2n(aF), at0=t2n(aT), bf=t2n(bF), bt0=t2n(bT);
  if ([af,at0,bf,bt0].some(Number.isNaN)) return false;
  let at=at0, bt=bt0;
  if (at<=af) at+=1440; if (bt<=bf) bt+=1440;
  return Math.max(af,bf)<Math.min(at,bt)
      || Math.max(af,bf+1440)<Math.min(at,bt+1440)
      || Math.max(af+1440,bf)<Math.min(at+1440,bt);
}



  async function getJSON(url){
    const r = await fetch(url, {credentials:'same-origin'});
    if (!r.ok) throw new Error(url);
    return r.json();
  }

  const REST_SLOTS    = (window.RR_CFG && RR_CFG.rest_slots) || '/wp-json/risereserve/v1/slots';
  const REST_AVAIL    = (window.RR_CFG && RR_CFG.rest_availability) || '/wp-json/risereserve/v1/availability';
  const REST_CART_ADD = (window.RR_CFG && RR_CFG.rest_cart_add) || '/wp-json/risereserve/v1/cart/add';

  $(document).on('click', '#rr_s_submit', function(){
    const root = $(this).closest('.rr-searchbar');
    const dest = root.data('results') || window.location.href;
    const date = $('#rr_s_date').val();
    const ppl  = toInt($('#rr_s_people').val(), 1);
    const hrs  = toInt($('#rr_s_hours').val(), 2);
    const url  = new URL(dest, window.location.origin);
    if (date) url.searchParams.set('date', date);
    url.searchParams.set('guests', ppl);
    url.searchParams.set('duration', hrs);
    window.location.href = url.toString();
  });

  async function loadSlots(date, guests, duration){
    const q = new URLSearchParams({date, guests, duration});
    return getJSON(REST_SLOTS + '?' + q.toString());
  }
  async function loadAvailability(hallId, date){
    return getJSON(REST_AVAIL + `?hall_id=${encodeURIComponent(hallId)}&date=${encodeURIComponent(date)}`);
  }

  function renderResults(data){
    const $list = $('#rr_r_list'), $empty = $('#rr_r_empty'), $sum = $('#rr_r_summary');
    if (!$list.length) return;

    $list.empty(); $empty.hide(); $sum.text('');
    if (!data || !Array.isArray(data.halls) || data.halls.length === 0){ $empty.show(); return; }

    const durH = (data.duration_minutes && data.duration_minutes/60) || '';
    $sum.text(`${data.date || ''} ${durH ? '· '+durH+'h' : ''}`);

    data.halls.forEach(h=>{
      const $card = $('<div class="rr-hall-card"></div>');
      $card.append(`<div class="rr-hall-header"><h3>${h.title || ''}</h3><div class="rr-hall-meta">${h.capacity ? h.capacity+' pers' : ''}</div></div>`);
      const $slots = $('<div class="rr-slot-list"></div>');

      const slots = Array.isArray(h.slots) ? h.slots : [];
      if (slots.length === 0){
        $slots.append('<div class="rr-empty">No free slots</div>');
      } else {
        slots.forEach(s=>{
          const from = (s.from || '').slice(0,5);
          const to   = (s.to   || '').slice(0,5);
          if (!from || !to) return;
          const priceHtml = s.price_html || (s.price ? String(s.price) : '');
          const $btn = $(
            `<button type="button" class="rr-slot rr-slot-active">
               <span class="rr-time">${from} → ${to}</span>
               ${priceHtml ? `<span class="rr-price">${priceHtml}</span>` : ''}
             </button>`
          );
          // IMPORTANT: hall id field is hall_id
          $btn.attr({'data-hall-id': String(h.hall_id), 'data-date': data.date || '', 'data-from': from, 'data-to': to});
          $btn.prop('disabled', false).removeAttr('aria-disabled');
          $btn.on('click', ()=>document.dispatchEvent(new CustomEvent('rr:slot:selected',{
            detail:{ hall_id:h.hall_id, date:data.date, from, to, price:s.price, btn:$btn[0] }
          })));
          $slots.append($btn);
        });
      }

      $card.append($slots);
      $list.append($card);
    });

    const hallIds = [...new Set(data.halls.map(h=>String(h.hall_id)))];
    hallIds.forEach(hid => markBookedForHall(hid, data.date || '', data.step || 30));
  }

  function markBookedForHall(hallId, date, stepGuess){
    if (!hallId || !date) return;
    const slotStep = toInt(stepGuess, 30);

    loadAvailability(hallId, date).then(data=>{
      const raw = Array.isArray(data.booked_ranges) ? data.booked_ranges : [];
      const gap = toInt(data.cleaning_gap, 0);

      // expand to +gap (exact minutes; do NOT round to step)
        // expand booked ranges as-is; backend already includes cleaning gap
  const blocked = raw.map(r => ({
    from: String(r.from||'').slice(0,5),
    to:   String(r.to||'').slice(0,5)
  }));


      // 1) clear
      document.querySelectorAll(`[data-hall-id="${hallId}"][data-date="${date}"][data-from][data-to]`).forEach(el=>{
        el.classList.remove('rr-slot-booked','is-disabled');
        el.classList.add('rr-slot-active');
        el.removeAttribute('aria-disabled');
        el.disabled = false;
        const badge = el.querySelector('.rr-badge-booked'); if (badge) badge.remove();
      });

      // 2) apply blocks
      document.querySelectorAll(`[data-hall-id="${hallId}"][data-date="${date}"][data-from][data-to]`).forEach(el=>{
        const from = el.getAttribute('data-from').slice(0,5);
        const to   = el.getAttribute('data-to').slice(0,5);
        const hit  = blocked.some(r => overlaps(from, to, r.from, r.to));
        if (hit){
          el.classList.add('rr-slot-booked','is-disabled');
          el.classList.remove('rr-slot-active');
          el.setAttribute('aria-disabled','true');
          el.disabled = true;
          if (!el.querySelector('.rr-badge-booked')) {
            const b=document.createElement('span'); b.className='rr-badge-booked'; b.textContent='BOOKED'; el.appendChild(b);
          }
        }
      });
    }).catch(()=>{});
  }

  // Add-to-cart handler for your custom event
  // replace your existing addEventListener for slot selection with this:
(function(){
  async function onSlot(ev){
    const d = ev.detail || {};
    const btn = d.btn; if (btn) btn.disabled = true;

    const payload = {
      hall_id: d.hall_id,
      date:    d.date,
      from:    d.from,
      to:      d.to,
      guests:  $('#rr_r_people').val() || $('#rr_s_people').val() || '1'
    };

    const url = (window.RR_CFG && RR_CFG.rest_cart_add) || '/wp-json/risereserve/v1/cart/add';
    try{
      const res = await fetch(url, {
        method: 'POST',
        headers: {'Content-Type':'application/json'},
        credentials:'same-origin',
        body: JSON.stringify(payload)
      });
      if (!res.ok) {
        const txt = await res.text();
        console.error('cart/add failed:', txt);
        throw new Error('HTTP '+res.status);
      }

      const json = await res.json();
      if (json && json.redirect) window.location.href = json.redirect;
      else { alert('Added to cart'); if (btn) btn.disabled = false; }
    }catch(e){
      alert('Could not add to cart');
      if (btn) btn.disabled = false;
    }
  }

  // support BOTH spellings just in case
  ['rr:slot:selected','rr:slot-selected'].forEach(evt =>
    document.addEventListener(evt, onSlot)
  );
})();


  // init
  $(function(){
    const p = new URLSearchParams(window.location.search);
    const date = p.get('date'), guests = p.get('guests'), duration = p.get('duration');
    if ($('#rr_r_date').length) {
      if (date)     $('#rr_r_date').val(date);
      if (guests)   $('#rr_r_people').val(guests);
      if (duration) $('#rr_r_hours').val(duration);
      if (date && guests && duration) loadSlots(date, guests, duration).then(renderResults).catch(()=>$('#rr_r_empty').show());
    }
  });

  $(document).on('click', '#rr_r_reload', function(){
    const date = $('#rr_r_date').val();
    const guests = $('#rr_r_people').val() || '1';
    const duration = $('#rr_r_hours').val() || '2';
    const url = new URL(window.location.href);
    if (date) url.searchParams.set('date', date);
    url.searchParams.set('guests', guests);
    url.searchParams.set('duration', duration);
    window.location.href = url.toString();
  });

})(jQuery);