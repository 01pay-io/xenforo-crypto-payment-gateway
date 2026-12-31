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

        private static function prefix($p) { return preg_replace('/[^\w.:\-#\/]/', '', (string)$p); }

        /** The price in USD, or null when the store currency is not USD and no rate is set. */
        public static function usd($total, $currency, $rate = '')
        {
            $total = (float)$total;
            if (strtoupper(trim((string)$currency)) !== 'USD') {
                $rate = (float)str_replace(',', '.', trim((string)$rate));
                if (!is_finite($rate) || $rate <= 0) return null;
                $total *= $rate;
            }
            $usd = round($total, 2);
            return $usd > 0 ? $usd : null;
        }

        /**
         * The checkout for this order and total: the same one while it can still be paid, a fresh one after it expired.
         * $extra: description, success_url, cancel_url, callback_url.
         */
        public static function open(OnePay_Lite $api, $prefix, $id, $total, $usd, array $extra = array())
        {
            $base = self::prefix($prefix) . $id . '-' . (int)round((float)$total * 100);
            if (strlen($base) > 90) throw new RuntimeException('The order id is too long.');
            if (isset($extra['description'])) {
                $extra['description'] = function_exists('mb_substr') ? mb_substr($extra['description'], 0, 200, 'UTF-8') : substr($extra['description'], 0, 200);
            }
            $extra = array_filter($extra, 'strlen');
            foreach (OnePay_Lite::tries(2) as $end) {
                try {
                    $c = $api->createCheckout(array('order_id' => $base . $end, 'amount_usd' => $usd) + $extra);
                } catch (RuntimeException $e) {
                    if ($e->getCode() === 409) continue; // opened earlier at another exchange rate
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
            $usd = self::usd($total, $currency, $rate);
            if ($usd === null) return false;
            // USD: to the cent. Another currency: the shop may have edited its rate since the checkout was opened.
            $least = strtoupper(trim((string)$currency)) === 'USD' ? $usd - 0.005 : $usd * 0.8;
            return (float)$c['amount_usd'] >= $least;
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
