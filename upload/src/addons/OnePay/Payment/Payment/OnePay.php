<?php

namespace OnePay\Payment\Payment;

use XF\Entity\PaymentProfile;
use XF\Entity\PurchaseRequest;
use XF\Http\Request;
use XF\Mvc\Controller;
use XF\Payment\AbstractProvider;
use XF\Payment\CallbackState;
use XF\Purchasable\Purchase;

require_once dirname(__DIR__) . '/lib/OnePayLite.php';
require_once dirname(__DIR__) . '/lib/OnePayOrder.php';

/**
 * 01Pay for XenForo 2.2+: crypto payments, one-off purchases only (nothing can take next month's money without the
 * member paying again).
 *
 * The purchase is granted only after 01Pay itself says so: the webhook's signature is checked, then the checkout is
 * read from the API and must be paid, for this purchase request and for its full cost.
 */
class OnePay extends AbstractProvider
{
	const PREFIX = 'xf-';

	public function getTitle()
	{
		return '01Pay — crypto';
	}

	public function getApiEndpoint()
	{
		return \OnePay_Order::URL;
	}

	protected function api(array $options)
	{
		return new \OnePay_Lite($options['base_url'] ?? \OnePay_Order::URL, $options['api_key'] ?? '');
	}

	public function verifyConfig(array &$options, &$errors = [])
	{
		foreach (['base_url', 'api_key', 'webhook_secret', 'usd_rate'] as $k)
		{
			$options[$k] = trim((string) ($options[$k] ?? ''));
		}
		$options['base_url'] = $options['base_url'] ?: \OnePay_Order::URL;
		$rate = str_replace(',', '.', $options['usd_rate']);

		if (!\OnePay_Lite::validBase($options['base_url']))
		{
			$errors[] = 'The 01Pay address must be https://app.01pay.io';
		}
		if (!\OnePay_Lite::validKey($options['api_key']))
		{
			$errors[] = 'That is not a 01Pay API key. It starts with 01p_live_ or 01p_test_.';
		}
		if (strpos($options['webhook_secret'], 'whsec_') !== 0)
		{
			$errors[] = 'The webhook secret starts with whsec_. You will find it in the 01Pay dashboard → Webhooks.';
		}
		if ($rate !== '' && (!is_numeric($rate) || (float) $rate <= 0))
		{
			$errors[] = 'The USD rate must be a number, for example 1.08.';
		}
		return !$errors;
	}

	public function verifyCurrency(PaymentProfile $paymentProfile, $currencyCode)
	{
		return \OnePay_Order::price(1000, $currencyCode, $paymentProfile->options['usd_rate'] ?? '') !== null;
	}

	public function supportsRecurring(PaymentProfile $paymentProfile, $unit, $amount, &$result = self::ERR_NO_RECURRING)
	{
		$result = self::ERR_NO_RECURRING;
		return false;
	}

	public function initiatePayment(Controller $controller, PurchaseRequest $purchaseRequest, Purchase $purchase)
	{
		$options = $purchase->paymentProfile->options;
		$price = \OnePay_Order::price($purchase->cost, $purchase->currency, $options['usd_rate'] ?? '');
		try
		{
			if ($price === null)
			{
				throw new \RuntimeException('No rate for ' . $purchase->currency . '.');
			}
			$c = \OnePay_Order::open($this->api($options), self::PREFIX, $this->orderKey($purchaseRequest->request_key), $purchase->cost, $price, [
				'description'  => (string) $purchase->title,
				'success_url'  => (string) $purchase->returnUrl,
				'cancel_url'   => (string) $purchase->cancelUrl,
				'callback_url' => \XF::app()->options()->boardUrl . '/payment_callback.php?_xfProvider=onepay&request_key=' . rawurlencode($purchaseRequest->request_key),
			]);
		}
		catch (\Exception $e)
		{
			\XF::logException($e, false, '01Pay: ');
			return $controller->error('Crypto payments are unavailable right now. Please try again in a minute.');
		}
		return $controller->redirect($c['pay_url'], '');
	}

	/** Request keys may hold - and _, which the 01Pay order id uses as separators here. */
	protected function orderKey($requestKey)
	{
		return substr(hash('sha256', $requestKey), 0, 40);
	}

	public function setupCallback(Request $request)
	{
		$state = new CallbackState();
		$state->requestKey = $request->filter('request_key', 'str');
		$state->inputRaw = $request->getInputRaw();
		$state->inputFiltered = [
			'timestamp' => (string) $request->getServer('HTTP_X_01PAY_TIMESTAMP', ''),
			'signature' => (string) $request->getServer('HTTP_X_01PAY_SIGNATURE', ''),
			'event_id'  => (string) $request->getServer('HTTP_X_01PAY_EVENT_ID', ''),
		];
		return $state;
	}

	protected function refuse(CallbackState $state, $message, $httpCode, $type = 'error')
	{
		$state->logType = $type;
		$state->logMessage = $message;
		$state->httpCode = $httpCode;
		return false;
	}

	public function validateCallback(CallbackState $state)
	{
		$pr = $state->requestKey ? $state->getPurchaseRequest() : null;
		$profile = $pr ? $state->getPaymentProfile() : null;
		if (!$pr || !$profile || $pr->provider_id !== 'onepay')
		{
			return $this->refuse($state, 'No 01Pay purchase matches this webhook.', 404);
		}
		$options = $profile->options;

		$in = $state->inputFiltered;
		$event = \OnePay_Lite::verifyWebhook($state->inputRaw, $in['timestamp'], $in['signature'], $in['event_id'], $options['webhook_secret'] ?? '');
		if (!$event)
		{
			return $this->refuse($state, 'The signature of the webhook is wrong.', 401);
		}
		$checkoutId = (string) ($event['data']['checkout_id'] ?? '');
		if ($checkoutId === '')
		{
			return false;
		}
		try
		{
			$c = $this->api($options)->getCheckout($checkoutId); // never trust the webhook body alone
		}
		catch (\Exception $e)
		{
			return $this->refuse($state, '01Pay could not be asked about ' . $checkoutId . ': ' . $e->getMessage(), $e->getCode() === 404 ? 200 : 502);
		}
		if (!\OnePay_Lite::isPaid($c))
		{
			// "created", "expired" and so on: answered with 200 and not logged, except money that came too late.
			return $c['status'] === 'late' ? $this->refuse($state, 'The payment came after the time to pay ran out. Nothing was granted; the money is in your 01Pay account.', 200, 'info') : false;
		}
		$state->inputFiltered = ['checkout' => $c];
		$state->transactionId = \OnePay_Order::txid($c);
		return true;
	}

	public function validateCost(CallbackState $state)
	{
		$pr = $state->getPurchaseRequest();
		$c = $state->inputFiltered['checkout'];
		if (!\OnePay_Order::pays($c, self::PREFIX, $this->orderKey($pr->request_key), $pr->cost_amount, $pr->cost_currency, $state->getPaymentProfile()->options['usd_rate'] ?? ''))
		{
			return $this->refuse($state, sprintf('%s is paid, but not for this purchase of %s %s. Not applied; check it by hand.', $c['id'], $pr->cost_amount, $pr->cost_currency), 200);
		}
		return true;
	}

	public function getPaymentResult(CallbackState $state)
	{
		$state->paymentResult = CallbackState::PAYMENT_RECEIVED;
	}

	public function prepareLogData(CallbackState $state)
	{
		$c = $state->inputFiltered['checkout'] ?? null;
		$state->logDetails = $c ? ['checkout' => $c['id'], 'status' => $c['status'], 'amount' => \OnePay_Order::money($c), 'payment' => \OnePay_Order::summary($c)] : [];
	}
}
