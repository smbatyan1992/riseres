<?php
/**
 * Build slots per hall:
 *  - resolve hours (incl. overnight),
 *  - collect busy from DB + manual blocks + CPT holds,
 *  - apply cleaning gap to the END of each busy window,
 *  - merge windows,
 *  - compute free windows and generate slots:
 *      grid on step + free-window anchored starts (so 14:10 appears with cleaning=10).
 */
namespace RiseReserve\Domain;

if (!defined('ABSPATH')) exit;

class Availability {

    public function for_date(string $date, int $guests, int $durationMinutes, int $stepMinutes, bool $debug=false): array {
        $result = ['halls' => []];

        $durationMinutes = max(30, (int)$durationMinutes);
        $stepMinutes     = max(5,  (int)$stepMinutes);

        // All halls, stable order
        $hall_posts = get_posts([
            'post_type'      => 'rr_hall',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'menu_order title',
            'order'          => 'ASC',
        ]);

        foreach ($hall_posts as $post) {
            $hall_id  = (int)$post->ID;
            $title    = get_the_title($hall_id);
            $capacity = (int)get_post_meta($hall_id, '_rr_capacity', true);

            // capacity filter (hide undersized halls)
            if ($capacity > 0 && $guests > $capacity) continue;

            $dbg = [];

            $hours = $this->resolve_hours_for_date($hall_id, $date, $dbg);
            $hours = $this->normalize_hours_or_fallback($hours, $dbg);

            if (!empty($hours['closed'])) {
                $row = ['hall_id'=>$hall_id,'title'=>$title,'capacity'=>$capacity,'slots'=>[]];
                if ($debug) $row['_debug'] = $dbg;
                $result['halls'][] = $row;
                continue;
            }

            $cleanMin = $this->get_cleaning_minutes($hall_id);
            $busy     = $this->busy_windows_with_cleaning_and_blocks($hall_id, $date, $hours, $cleanMin, $dbg);

            $slots = $this->build_slots_grid_plus_free_anchored(
                $hours['open'], $hours['close'],
                $busy,
                $durationMinutes, $stepMinutes
            );

            // hide past (today)
            $today = current_time('Y-m-d');
            if ($date === $today) {
                $now = current_time('H:i');
                $slots = array_values(array_filter($slots, fn($sl) => strcmp($sl['from'], $now) > 0));
            }

            $row = [
                'hall_id'  => $hall_id,
                'title'    => $title,
                'capacity' => $capacity,
                'slots'    => $slots,
            ];
            if ($debug) $row['_debug'] = $dbg;

            $result['halls'][] = $row;
        }
        return $result;
    }

    // REST /availability uses this wrapper
    public function busy_ranges_api(int $hall_id, string $date, int $cleanMinutes = 0): array {
        $dbg = [];
        $hours = $this->normalize_hours_or_fallback(
            $this->resolve_hours_for_date($hall_id, $date, $dbg),
            $dbg
        );
        if (!empty($hours['closed'])) return [];
        if ($cleanMinutes <= 0) $cleanMinutes = $this->get_cleaning_minutes($hall_id);
        return $this->busy_windows_with_cleaning_and_blocks($hall_id, $date, $hours, $cleanMinutes, $dbg);
    }

    // ---------- hours ----------

    private function resolve_hours_for_date(int $hall_id, string $date, array &$dbg): array {
        $closed=false; $open=''; $close='';

        // Per-date JSON
        $per_json = (string)get_post_meta($hall_id, '_rr_day_hours', true);
        $per      = $per_json ? json_decode($per_json, true) : [];
        if (is_array($per) && isset($per[$date])) {
            $c = (array)$per[$date];
            if (!empty($c['closed'])) $closed = true;
            if (!empty($c['start']))  $open   = substr((string)$c['start'],0,5);
            if (!empty($c['end']))    $close  = substr((string)$c['end'],  0,5);
        }

        // Weekly JSON
        if (!$closed && (!$open || !$close)) {
            $w_json = (string)get_post_meta($hall_id, '_rr_work_hours', true);
            $w      = $w_json ? json_decode($w_json, true) : [];
            if (is_array($w) && !empty($w)) {
                $N = (int)date('N', strtotime($date)); // 1..7
                $d3 = strtolower(date('D', strtotime($date)));
                $dl = strtolower(date('l', strtotime($date)));
                foreach ([$d3,$dl,(string)$N] as $k) {
                    if (isset($w[$k]) && is_array($w[$k])) {
                        $v = $w[$k];
                        if (!$open  && !empty($v['start'])) $open  = substr((string)$v['start'],0,5);
                        if (!$close && !empty($v['end']))   $close = substr((string)$v['end'],  0,5);
                        break;
                    }
                }
            }
        }

        $dbg['resolved_hours'] = ['closed'=>$closed,'open'=>$open,'close'=>$close];
        return ['closed'=>$closed,'open'=>$open,'close'=>$close];
    }

    private function normalize_hours_or_fallback(array $hours, array &$dbg): array {
        if (!empty($hours['closed'])) { $dbg['hours_fallback']='closed'; return $hours; }
        $open  = substr((string)($hours['open']  ?? ''),0,5);
        $close = substr((string)($hours['close'] ?? ''),0,5);

        $o = $this->t2n($open); $c = $this->t2n($close);
        if ($o < 0 || $c < 0) {
            $hours['open']  = substr(get_option('risereserve_default_open',  '09:00'),0,5);
            $hours['close'] = substr(get_option('risereserve_default_close','22:00'),0,5);
            $dbg['hours_fallback']='options_or_default';
            return $hours;
        }
        return ['closed'=>false, 'open'=>$open, 'close'=>$close];
    }

    // ---------- busy ----------

    private function busy_windows_with_cleaning_and_blocks(int $hall_id, string $date, array $hours, int $cleanMinutes, array &$dbg): array {
        global $wpdb;

        $busy = [];

        // Detect booking table
        foreach ([$wpdb->prefix.'rr_bookings', $wpdb->prefix.'riseres_bookings', $wpdb->prefix.'rise_reserve_bookings'] as $cand) {
            $has = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $cand));
            if ($has) { $table = $cand; break; }
        }
        if (empty($table)) { $dbg['busy_table']='not_found'; return []; }

        // column sets we handle
        $cols = $wpdb->get_results("SHOW COLUMNS FROM {$table}");
        $names = $cols ? wp_list_pluck($cols, 'Field') : [];
        $dateCol = in_array('date',       $names,true) ? 'date'       : (in_array('booking_date',$names,true) ? 'booking_date' : '');
        $fromCol = in_array('from_time',  $names,true) ? 'from_time'  : (in_array('start_time',  $names,true) ? 'start_time'   : '');
        $toCol   = in_array('to_time',    $names,true) ? 'to_time'    : (in_array('end_time',    $names,true) ? 'end_time'     : '');
        $statusCol = in_array('status',   $names,true) ? 'status'     : (in_array('order_status',$names,true) ? 'order_status' : '');
        if (!$dateCol || !$fromCol || !$toCol) { $dbg['busy_cols']='not_matched'; return []; }

        // map possible external hall ids
        $ids = [$hall_id];
        foreach (['_rr_table_hall_id','_rr_legacy_hall_id','_rr_external_hall_id','_rr_number'] as $m) {
            $v = (int)get_post_meta($hall_id, $m, true); if ($v) $ids[]=$v;
        }
        $ids = array_values(array_unique(array_filter($ids, fn($v)=>$v>0)));

        // base date rows
        $place = implode(',', array_fill(0,count($ids),'%d'));
        $sql = "SELECT {$fromCol} AS f, {$toCol} AS t".($statusCol?", {$statusCol} AS s":'')." FROM {$table} WHERE hall_id IN ({$place}) AND {$dateCol}=%s";
        $args = array_merge($ids, [$date]);
        if ($statusCol) $sql .= " AND ( {$statusCol} IS NULL OR {$statusCol}='' OR {$statusCol} NOT IN('cancelled','canceled','failed','refunded') )";
        $rows = $wpdb->get_results($wpdb->prepare($sql,$args));
        foreach ($rows as $r) {
            $f = substr((string)$r->f,0,5); $t = substr((string)$r->t,0,5);
            if ($this->t2n($f)>=0 && $this->t2n($t)>$this->t2n($f)) $busy[] = [$f,$t];
        }

        // Manual blocks from rules/day object
        foreach ($this->get_manual_blocks_for_date($hall_id, $date, $hours) as $b) $busy[] = $b;

        // CPT pending holds with hold_until future
        $now = current_time('mysql');
        $pending = get_posts([
            'post_type'   => 'rr_booking',
            'post_status' => 'publish',
            'numberposts' => -1,
            'meta_query'  => [
                ['key'=>'_rr_hall_id','value'=>$hall_id,'compare'=>'='],
                ['key'=>'_rr_date',   'value'=>$date,   'compare'=>'='],
                ['key'=>'_rr_status', 'value'=>'pending','compare'=>'='],
            ],
        ]);
        foreach ($pending as $p) {
            $until = get_post_meta($p->ID,'_rr_hold_until',true);
            if ($until && $until > $now) {
                $f = substr((string)get_post_meta($p->ID,'_rr_from',true),0,5);
                $t = substr((string)get_post_meta($p->ID,'_rr_to',true),  0,5);
                if ($this->t2n($f)>=0 && $this->t2n($t)>$this->t2n($f)) $busy[] = [$f,$t];
            }
        }

        // Apply cleaning to the end; handle wrap
        $gap = max(0,(int)$cleanMinutes);
        $out = [];
        foreach ($busy as [$from,$to]) {
            $fN=$this->t2n($from); $tN=$this->t2n($to);
            if ($tN <= $fN) $tN += 1440;  // wrap busy end
            $tN += $gap;
            $out[] = [$this->n2t($fN), $this->n2t($tN)];
        }

        // Merge
        usort($out, fn($a,$b)=>strcmp($a[0],$b[0]));
        $merged=[];
        foreach ($out as $win) {
            if (!$merged) { $merged[]=$win; continue; }
            $last =& $merged[count($merged)-1];
            $lF=$this->t2n($last[0]); $lT=$this->t2n($last[1]); if ($lT <= $lF) $lT+=1440;
            $wF=$this->t2n($win[0]);  $wT=$this->t2n($win[1]);  if ($wT <= $wF) $wT+=1440;
            if ($wF <= $lT) { if ($wT > $lT) $last[1] = $win[1]; }
            else { $merged[] = $win; }
        }

        $dbg['busy_table'] = $table;
        $dbg['busy']       = $merged;
        return $merged;
    }

    private function get_manual_blocks_for_date(int $hall_id, string $date, array $hours): array {
        $out = [];
        $json = (string)get_post_meta($hall_id,'_rr_day_prices',true);
        $map  = $json ? json_decode($json,true) : [];
        if (!is_array($map) || !isset($map[$date])) return $out;
        $ov = $map[$date];

        // day object (pure or combined)
        if (is_array($ov) && !empty($ov['block_day'])) {
            $out[] = [ substr($hours['open'],0,5), substr($hours['close'],0,5) ];
        }

        // rules (combined) or legacy array
        $rules = [];
        if (is_array($ov) && !empty($ov['rules']) && is_array($ov['rules'])) $rules=$ov['rules'];
        elseif (is_array($ov) && array_key_exists(0,$ov)) $rules=$ov;

        foreach ($rules as $r) {
            if (!empty($r['block'])) {
                $rf = substr((string)($r['from']??''),0,5);
                $rt = substr((string)($r['to']  ??''),0,5);
                if ($this->t2n($rf)>=0 && $this->t2n($rt)>$this->t2n($rf)) $out[] = [$rf,$rt];
            }
        }
        return $out;
    }

    // ---------- slots ----------

    private function build_slots_grid_plus_free_anchored(string $open, string $close, array $busy, int $duration, int $step): array {
        $o = $this->t2n($open); $c = $this->t2n($close);
        if ($o < 0 || $c < 0) return [];
        if ($c <= $o) $c += 1440; // overnight

        // free windows = working – busy
        $free = [];
        $cursor = $o;
        foreach ($busy as [$bF,$bT]) {
            $bf=$this->t2n($bF); $bt=$this->t2n($bT);
            if ($bt <= $bf) $bt += 1440;
            if ($bt <= $o || $bf >= $c) continue;
            $bf = max($bf,$o);
            $bt = min($bt,$c);
            if ($bf > $cursor) $free[] = [$cursor,$bf];
            $cursor = max($cursor,$bt);
        }
        if ($cursor < $c) $free[] = [$cursor,$c];

        // (1) grid
        $cand = [];
        for ($s=$o; $s + $duration <= $c; $s += $step) $cand[] = $s;

        // (2) free-window anchored
        foreach ($free as [$fs,$fe]) for ($s=$fs; $s + $duration <= $fe; $s += $step) $cand[] = $s;

        $cand = array_values(array_unique(array_map('intval',$cand)));
        sort($cand);

        $out=[];
        foreach ($cand as $s) {
            $e = $s + $duration;
            if ($e > $c) continue;
            $out[] = ['from'=>$this->n2t($s), 'to'=>$this->n2t($e), 'status'=>'available'];
        }
        return $out;
    }

    // ---------- utils ----------

    private function get_cleaning_minutes(int $hall_id): int {
        // accept multiple option keys for backward compatibility
        $keys = ['risereserve_cleaning_minutes','rise_reserve_cleaning_minutes','rr_cleaning_minutes'];
        foreach ($keys as $k) {
            $v = get_option($k, null);
            if ($v !== null && $v !== '') return max(0,(int)$v);
        }
        // per-hall override (optional)
        $m = (int)get_post_meta($hall_id,'_rr_cleaning_minutes',true);
        if ($m) return max(0,$m);
        return 0;
    }

    private function t2n(string $t): int {
        $t=substr(trim($t),0,5); if(!preg_match('/^\d{2}:\d{2}$/',$t)) return -1;
        [$h,$m]=array_map('intval',explode(':',$t,2)); if($h<0||$h>23||$m<0||$m>59) return -1;
        return $h*60+$m;
    }
    private function n2t(int $n): string { if($n<0)$n=0; return sprintf('%02d:%02d', (int)floor($n/60)%24, $n%60); }
}