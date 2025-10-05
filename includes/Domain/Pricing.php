<?php

/**
 * File: includes/Domain/Pricing.php
 * Namespace: RiseReserve\Domain
 *
 * База: _rr_base_price (за час).
 * Пер-дневные цены в _rr_day_prices:
 *   a) Объект (на весь день): { "YYYY-MM-DD": { price_type:"fixed|percent", amount:float } }
 *   b) Массив правил по диапазонам времени: { "YYYY-MM-DD": [ {from:"HH:MM", to:"HH:MM", type:"fixed|percent", amount:float}, ... ] }
 *
 * Правила интерпретируем ТАК, как вы просили:
 *  - fixed  — это ПОЛНАЯ ИТОГОВАЯ ЦЕНА слота (override).
 *  - percent — это ПРОДАЖНАЯ ЦЕНА как % от базовой цены (sale). 80 => 80% от базы, 120 => 120% от базы.
 */

namespace RiseReserve\Domain;

if (! defined('ABSPATH')) exit;

class Pricing
{

    /**
     * Посчитать цену слота.
     *
     * @param int    $hall_id
     * @param string $date             YYYY-MM-DD
     * @param string $slotFrom         HH:MM
     * @param string $slotTo           HH:MM
     * @param int    $durationMinutes  мин. длительность слота
     * @param bool   $debug
     * @return array { rate:float, price:float, psrc:string, _pdebug?:array }
     */
    public function calc_slot_price(int $hall_id, string $date, string $slotFrom, string $slotTo, int $durationMinutes, bool $debug = false): array
    {
        $base_rate   = (float) get_post_meta($hall_id, '_rr_base_price', true);
        if ($base_rate < 0) $base_rate = 0.0;

        $hours      = max(0.5, $durationMinutes / 60); // 30m min
        $rate       = $base_rate;                      // hourly rate resolved
        $price      = round($rate * $hours, 2);
        $psrc       = 'base';

        $day_prices_json = (string) get_post_meta($hall_id, '_rr_day_prices', true);
        $day_prices      = $day_prices_json ? json_decode($day_prices_json, true) : [];
        if (!is_array($day_prices)) $day_prices = [];

        $dbg = null;
        if ($debug) {
            $dbg = [
                'raw_len'       => strlen($day_prices_json),
                'parsed_is_arr' => is_array($day_prices),
                'keys'          => is_array($day_prices) ? array_keys($day_prices) : [],
                'have_date_key' => array_key_exists($date, $day_prices),
                'midMin'        => null,
                'matched'       => false,
                'matched_rule'  => null,
                'raw_sample'    => substr($day_prices_json, 0, 200),
            ];
        }

        if (isset($day_prices[$date])) {
            $rulesOrObj = $day_prices[$date];

            // midpoint of slot
            $startMin = array_sum(array_map('intval', explode(':', $slotFrom))) * 60; // wrong; fix below
            // — Correct midpoint calc:
            [$sf, $sm] = array_map('intval', explode(':', $slotFrom));
            [$ef, $em] = array_map('intval', explode(':', $slotTo));
            $sMin = $sf * 60 + $sm;
            $eMin = $ef * 60 + $em;
            $span = $eMin - $sMin;
            if ($span <= 0) $span += 1440;
            $mid  = ($sMin + (int)round($span / 2)) % 1440;
            if ($debug) $dbg['midMin'] = $mid;

            // rules array: pick first match by midpoint
            if (is_array($rulesOrObj) && isset($rulesOrObj[0]) && is_array($rulesOrObj[0])) {
                foreach ($rulesOrObj as $r) {
                    $type = (string)($r['type'] ?? '');
                    $from = (string)($r['from'] ?? '');
                    $to   = (string)($r['to']   ?? '');
                    $amt  = (float)  ($r['amount'] ?? 0);

                    if ($from === '' || $to === '') continue;
                    [$ff, $fm] = array_map('intval', explode(':', $from));
                    [$tf, $tm] = array_map('intval', explode(':', $to));
                    $fMin = $ff * 60 + $fm;
                    $tMin = $tf * 60 + $tm;

                    $in = false;
                    if ($tMin > $fMin) {
                        $in = ($mid >= $fMin && $mid < $tMin);
                    } elseif ($tMin < $fMin) {
                        $in = ($mid >= $fMin || $mid < $tMin);
                    }

                    if ($in) {
                        if ($type === 'fixed') {
                            $rate = max(0.0, $amt);                               // hourly override
                            $psrc = 'rule_fixed_rate';
                        } elseif ($type === 'percent') {
                            $rate = round($base_rate * max(0, $amt) / 100, 2);        // hourly sale
                            $psrc = 'rule_percent_rate';
                        } else {
                            continue;
                        }
                        if ($debug) {
                            $dbg['matched'] = true;
                            $dbg['matched_rule'] = ['type' => $type, 'from' => $from, 'to' => $to, 'amount' => $amt];
                        }
                        break;
                    }
                }
            }
            // day-wide object {price_type, amount} -> hourly logic
            elseif (is_array($rulesOrObj)) {
                $pt  = (string)($rulesOrObj['price_type'] ?? '');
                $amt = (float)  ($rulesOrObj['amount']     ?? 0);
                if ($pt === 'fixed') {
                    $rate = max(0.0, $amt);
                    $psrc = 'day_fixed_rate';
                } elseif ($pt === 'percent') {
                    $rate = round($base_rate * max(0, $amt) / 100, 2);
                    $psrc = 'day_percent_rate';
                }
            }
        }

        $price = round($rate * $hours, 2);

        $out = [
            'rate'  => $base_rate, // keep base rate for reference
            'price' => $price,
            'psrc'  => $psrc,
        ];
        if ($debug) $out['_pdebug'] = $dbg;
        return $out;
    }
}
