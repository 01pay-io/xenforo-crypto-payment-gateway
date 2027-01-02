<?php
/**
 * 01Pay client shared by the PHP plugins (WHMCS, OpenCart, Invision, Azuriom, Paymenter).
 * curl only: HTTPS, TLS verified, no redirects, 1 MB cap, 20 s timeout.
 * The same file is copied into every plugin; edit it here, then run plugins/sync-shared.sh.
 */
if (!class_exists('OnePay_Lite', false)) {
    final class OnePay_Lite
    {
        const PAID = array('paid', 'overpaid');
        private $base;
        private $key;
        private static $last;

        public function __construct($baseUrl, $apiKey)
        {
            $this->base = rtrim(trim((string)$baseUrl), '/');
            $this->key = trim((string)$apiKey);
            self::$last = $this;
        }

        public static function validKey($k) { return (bool)preg_match('/^(?:01p|cg)_(live|test)_[A-Za-z0-9_-]{40}$/', trim((string)$k)); }

        public static function validBase($url)
        {
            $u = parse_url(trim((string)$url));
            if (!$u || empty($u['host']) || empty($u['scheme']) || isset($u['user']) || isset($u['query'])) return false;
            if (isset($u['path']) && $u['path'] !== '' && $u['path'] !== '/') return false;
            $local = in_array($u['host'], array('localhost', '127.0.0.1'), true);
            return $u['scheme'] === 'https' || ($local && $u['scheme'] === 'http');
        }

        /** A merchant order id the API accepts: letters, digits and . : - # / _ ; at most 100. */
        public static function orderId($prefix, $id) { return substr(preg_replace('/[^\w.:\-#\/]/', '', $prefix . $id), 0, 100); }

        /**
         * Endings of the order id, tried in turn: a checkout that can no longer be paid keeps its id. Several numbers, then this
         * day, hour and minute, so that an invoice opened many days in a row never runs out of them.
         */
        public static function tries($from)
        {
            $out = array('');
            for ($n = $from; $n < $from + 5; $n++) $out[] = '-r' . $n;
            foreach (array(86400, 3600, 60) as $s) $out[] = '-r' . (int)floor(time() / $s);
            return $out;
        }

        public function createCheckout(array $body)
        {
            // As text: with some php.ini settings json_encode turns 19.99 into 19.989999999999998.
            if (isset($body['amount_usd'])) $body['amount_usd'] = number_format((float)$body['amount_usd'], 2, '.', '');
            return $this->call('POST', '/v1/checkouts', $body);
        }

        public function getCheckout($id)
        {
            if (!preg_match('/^chk_[A-Za-z0-9]{20}$/', (string)$id)) throw new RuntimeException('bad checkout id');
            return $this->call('GET', '/v1/checkouts/' . $id);
        }

        /** Dollars for one unit of a currency by 01Pay's current rate; 0 when it is not known. */
        public static function usdRate($currency)
        {
            try {
                $a = self::$last ? self::$last->call('GET', '/v1/currencies') : array();
            } catch (RuntimeException $e) {
                return 0.0;
            }
            foreach (isset($a['items']) && is_array($a['items']) ? $a['items'] : array() as $i) {
                if (isset($i['currency'], $i['usd']) && $i['currency'] === $currency) return (float)$i['usd'];
            }
            return 0.0;
        }

        public static function isPaid(array $c) { return in_array(isset($c['status']) ? $c['status'] : '', self::PAID, true); }

        /** Verify a webhook (raw body + headers). Returns the decoded event, or null. */
        public static function verifyWebhook($raw, $ts, $sig, $eventId, $secret, $tolerance = 300)
        {
            $ts = (string)$ts; $sig = (string)$sig;
            if ((string)$secret === '' || !preg_match('/^\d{9,12}$/', $ts) || strpos($sig, 'v1=') !== 0) return null;
            if (abs(time() - (int)$ts) > $tolerance) return null;
            if (!hash_equals('v1=' . hash_hmac('sha256', $ts . '.' . $raw, (string)$secret), $sig)) return null;
            $ev = json_decode($raw, true);
            return (is_array($ev) && isset($ev['id']) && $ev['id'] === (string)$eventId) ? $ev : null;
        }

        /** The three webhook headers from $_SERVER. */
        public static function headersFromServer()
        {
            return array(
                isset($_SERVER['HTTP_X_01PAY_TIMESTAMP']) ? $_SERVER['HTTP_X_01PAY_TIMESTAMP'] : '',
                isset($_SERVER['HTTP_X_01PAY_SIGNATURE']) ? $_SERVER['HTTP_X_01PAY_SIGNATURE'] : '',
                isset($_SERVER['HTTP_X_01PAY_EVENT_ID']) ? $_SERVER['HTTP_X_01PAY_EVENT_ID'] : '',
            );
        }

        private function call($method, $path, $body = null)
        {
            if (!self::validKey($this->key) || !self::validBase($this->base)) throw new RuntimeException('01Pay is not configured (address or API key).');
            $ch = curl_init($this->base . $path);
            $buf = '';
            $h = array('Authorization: Bearer ' . $this->key, 'Accept: application/json', 'User-Agent: 01pay-php-plugin/1.0');
            if ($body !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE)); }
            curl_setopt_array($ch, array(
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$buf) { if (strlen($buf) + strlen($chunk) > 1048576) return 0; $buf .= $chunk; return strlen($chunk); },
            ));
            $ok = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            if (PHP_VERSION_ID < 80000) curl_close($ch);
            if ($ok === false && $code === 0) throw new RuntimeException('01Pay is unreachable: ' . $err);
            $data = json_decode($buf, true);
            if ($code >= 400) throw new RuntimeException(is_array($data) && isset($data['message']) ? (string)$data['message'] : 'HTTP ' . $code, $code);
            if ($code >= 300 || !is_array($data)) throw new RuntimeException('Unexpected answer from 01Pay (HTTP ' . $code . ').', $code);
            return $data;
        }
    }
}
