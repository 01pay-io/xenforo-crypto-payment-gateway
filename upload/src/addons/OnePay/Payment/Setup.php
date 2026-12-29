<?php

namespace OnePay\Payment;

use XF\AddOn\AbstractSetup;

class Setup extends AbstractSetup
{
	/** XenForo finds payment providers in this table, not among the files. */
	public function install(array $stepParams = [])
	{
		$this->db()->insert('xf_payment_provider', [
			'provider_id'    => 'onepay',
			'provider_class' => 'OnePay\Payment:OnePay',
			'addon_id'       => 'OnePay/Payment',
		], false, 'provider_class = VALUES(provider_class), addon_id = VALUES(addon_id)');
	}

	public function upgrade(array $stepParams = [])
	{
		$this->install($stepParams);
	}

	/** Payment profiles and the history of purchases stay: they are the board's records. */
	public function uninstall(array $stepParams = [])
	{
		$this->db()->delete('xf_payment_provider', 'provider_id = ?', 'onepay');
	}
}
