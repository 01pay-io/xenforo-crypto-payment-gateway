<?php
/**
 * One way to turn a shop's order into a 01Pay checkout and back, shared by the PHP plugins.
 *
 * The 01Pay order id is "<prefix><order>-<total in cents>[-rN]": the total is part of it, so an order whose
 * total has changed gets a new checkout, and a checkout opened for another total never pays the order.
 * Edit it in plugins/_shared, then run plugins/sync-shared.sh.
 */
if (!class_exists('OnePay_Order', false)) {
    final class OnePay_Order
    {
        /** A checkout in these states cannot be paid any more. */
        const DEAD = array('expired', 'underpaid_closed', 'late');
        const URL = 'https://app.01pay.io';
        /** The currencies 01Pay converts itself. In any other the shop has to enter a rate. */
        const CURRENCIES = 'AED AFN ALL AMD ANG AOA AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CVE CZK DJF DKK DOP DZD '
            . 'EGP ETB EUR FJD GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD ISK JMD JOD JPY KES KGS KHR KMF KRW KWD KYD KZT LAK LBP LKR LRD LSL '
            . 'LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SEK '
            . 'SGD SHP SOS SRD SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX UYU UZS VES VND XAF XCD XOF XPF YER ZAR ZMW';

        private static function prefix($p) { return preg_replace('/[^\w.:\-#\/]/', '', (string)$p); }

        private static function code($currency) { return strtoupper(trim((string)$currency)); }

        /** The total as the shop shows it: three decimals in the few currencies that have them, two in the rest. */
        private static function sum($total, $currency) { return round((float)$total, in_array($currency, array('BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'), true) ? 3 : 2); }

        /**
         * What to ask 01Pay for. USD: amount_usd. Another currency: the price as it is, 01Pay converts it at the current rate;
         * with a rate entered in the shop: amount_usd at that rate. Null when the order cannot be priced.
         */
        public static function price($total, $currency, $rate = '')
        {
            $currency = self::code($currency);
            $rate = str_replace(',', '.', trim((string)$rate));
            if ($currency !== 'USD' && ($rate === '' || $rate === '0')) {
                $sum = self::sum($total, $currency);
                if ($sum <= 0 || !in_array($currency, explode(' ', self::CURRENCIES), true)) return null;
                return array('price_amount' => number_format($sum, 3, '.', ''), 'price_currency' => $currency);
            }
            if ($currency !== 'USD') {
                if (!is_numeric($rate) || !is_finite((float)$rate) || $rate <= 0) return null;
                $total = (float)$total * (float)$rate;
            }
            $usd = round((float)$total, 2);
            return $usd > 0 ? array('amount_usd' => $usd) : null;
        }

        /** "$43.09", or "1,000.00 CZK ($43.09)" for an order in another currency: for the shop's notes. */
        public static function money(array $c)
        {
            $usd = '$' . number_format((float)$c['amount_usd'], 2, '.', ',');
            if (empty($c['price_currency'])) return $usd;
            return number_format((float)$c['price_amount'], 2, '.', ',') . ' ' . $c['price_currency'] . ' (' . $usd . ')';
        }

        /**
         * The checkout for this order and total: the same one while it can still be paid, a fresh one after it expired.
         * $price: what price() gave. $extra: description, success_url, cancel_url, callback_url.
         */
        public static function open(OnePay_Lite $api, $prefix, $id, $total, array $price, array $extra = array())
        {
            $base = self::prefix($prefix) . $id . '-' . (int)round((float)$total * 100);
            if (strlen($base) > 90) throw new RuntimeException('The order id is too long.');
            if (isset($extra['description'])) {
                $extra['description'] = function_exists('mb_substr') ? mb_substr($extra['description'], 0, 200, 'UTF-8') : substr($extra['description'], 0, 200);
            }
            $extra = array_filter($extra, 'strlen');
            foreach (OnePay_Lite::tries(2) as $end) {
                try {
                    $c = $api->createCheckout(array('order_id' => $base . $end) + $price + $extra);
                } catch (RuntimeException $e) {
                    if ($e->getCode() === 409) continue; // opened earlier at another rate
                    throw $e;
                }
                if (!in_array(isset($c['status']) ? $c['status'] : '', self::DEAD, true)) return $c;
            }
            throw new RuntimeException('Too many expired payments for this order.');
        }

        /**
         * The order as 01Pay knows it: its number and a mark made of something only this order has (its random code or the
         * moment it was created). Order numbers start again in a reinstalled shop, and two shops may share an account:
         * without the mark an old paid checkout with the same number and total would pay a new order.
         */
        public static function ref($id, $own) { return $id . 'x' . substr(hash('sha256', 'onepay:' . $own), 0, 10); }

        /** Is this the order's own checkout? Those opened before the marks came carry the bare number. */
        public static function same($found, $ref) { return (string)$found === (string)$ref || (string)$found === strstr((string)$ref, 'x', true); }

        /** "<prefix><order>-<cents>[-rN]" → array(order, cents), or null when the order id is not from this shop. */
        public static function parse($prefix, $orderId)
        {
            return preg_match('/^' . preg_quote(self::prefix($prefix), '/') . '([A-Za-z0-9]+)-(\d+)(?:-r\d+)?$/', (string)$orderId, $m) ? array($m[1], (int)$m[2]) : null;
        }

        /** Is this checkout paid, for this order, and for its full total? */
        public static function pays(array $c, $prefix, $id, $total, $currency, $rate = '')
        {
            if (!OnePay_Lite::isPaid($c)) return false;
            $p = self::parse($prefix, isset($c['order_id']) ? $c['order_id'] : '');
            if (!$p || !self::same($p[0], $id) || $p[1] !== (int)round((float)$total * 100)) return false;
            return self::enough($c, $total, $currency, $rate);
        }

        /** Was this checkout opened for at least this total? */
        public static function enough(array $c, $total, $currency, $rate = '')
        {
            $currency = self::code($currency);
            // Opened in the shop's own currency: the very same price.
            if (!empty($c['price_currency'])) return $c['price_currency'] === $currency && (float)$c['price_amount'] >= self::sum($total, $currency) - 0.0005;
            $price = self::price($total, $currency, $rate);
            if (!isset($price['amount_usd'])) { // opened at a rate the shop has removed since: 01Pay's own rate is the measure
                $usd = (float)$total * OnePay_Lite::usdRate($currency);
                return $usd > 0 && (float)$c['amount_usd'] >= $usd * 0.8;
            }
            // USD: to the cent. At the shop's own rate: it may have been edited since the checkout was opened.
            return (float)$c['amount_usd'] >= ($currency === 'USD' ? $price['amount_usd'] - 0.005 : $price['amount_usd'] * 0.8);
        }

        /** The payment id shown in the shop: the invoice's, or the checkout's. */
        public static function txid(array $c) { return isset($c['invoice']['id']) ? (string)$c['invoice']['id'] : (string)$c['id']; }

        /** "10.5 USDT on TRON (TRC-20), invoice inv_…" for the order's notes. */
        public static function summary(array $c)
        {
            $i = isset($c['invoice']) && is_array($c['invoice']) ? $c['invoice'] : array();
            return trim((isset($i['received']) ? $i['received'] . ' ' : '') . (isset($i['coin']) ? $i['coin'] : '') . (isset($i['network_name']) ? ' on ' . $i['network_name'] : '') . ', ' . self::txid($c), ' ,');
        }

        /** Read the webhook of this request. array(event|null, http status to answer with when null). */
        public static function webhook($secret)
        {
            if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') return array(null, 405);
            $raw = (string)file_get_contents('php://input', false, null, 0, 65537);
            if (strlen($raw) > 65536) return array(null, 413);
            list($ts, $sig, $id) = OnePay_Lite::headersFromServer();
            $ev = OnePay_Lite::verifyWebhook($raw, $ts, $sig, $id, $secret);
            return $ev ? array($ev, 200) : array(null, 401);
        }
    }
}
