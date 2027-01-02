[![XenForo crypto payment add-on by 01Pay](.github/banner.png)](https://01pay.io/integrations/xenforo/)

# XenForo crypto payment add-on

Members of your forum buy account upgrades with USDT, Bitcoin, Litecoin and other coins. The user group is granted automatically, as with any other payment in XenForo.

**[Download 01pay-xenforo.zip](https://github.com/01pay-io/xenforo-crypto-payment-gateway/releases/latest/download/01pay-xenforo.zip)** · [Setup guide](https://01pay.io/integrations/xenforo/) · [Create an account](https://app.01pay.io/?lang=en#register) · [API reference](https://app.01pay.io/docs)

| | |
|---|---|
| Works with | XenForo 2.2 and 2.3, PHP 7.4+ |
| Version | 1.7.0 |
| Coins | USDT, USDC, BTC, ETH, SOL, BNB, TRX, LTC, DOGE and others on 24 networks |
| Fee | 0.4% of each credited payment, no monthly cost |
| Chargebacks | None: a confirmed crypto transfer cannot be reversed |
| License | MIT |

## How it works

1. The member chooses 01Pay in XenForo and gets to the payment page.
2. They pick a coin and a network and pay from any wallet by address or QR code. The amount holds for 60 minutes.
3. 01Pay confirms the transfer in the network and notifies the add-on. XenForo marks the purchase as paid.

The money goes to your 01Pay balance in dollars. On EVM networks and Solana you can also have it sent [straight to your own wallet](https://01pay.io/non-custodial-crypto-payment-gateway/).

## Install

1. Download `01pay-xenforo.zip`.
2. In the admin panel open **Add-ons → Install/upgrade from archive** and upload the file. If there is no upload button, copy the contents of the `upload` folder to the server.
3. Go to **Setup → Payment profiles**, click **Add payment profile** and choose 01Pay.
4. Paste the gateway address, API key and webhook secret.
5. Add this profile to the account upgrade you sell and test a purchase.

You need three things from the [01Pay dashboard](https://app.01pay.io):

| Setting | Where to get it |
|---|---|
| Gateway address | `https://app.01pay.io` |
| API key | **API keys**, with two permissions: create and read invoices. Withdrawal rights are not needed |
| Webhook secret | **Webhooks**, the signing secret |

## Store currency

Prices may be in euros, zlotys, liras and more than 130 other currencies. Leave the rate field empty: 01Pay converts the order at the current rate, and the buyer sees your price and the exact amount in the coin.

To use your own rate, enter how many dollars one unit of your currency is worth, for example `1.08` for the euro. You also need it for a currency that is not in the [list](https://01pay.io/docs/#currencies).

## Good to know

- One-time purchases are supported. Upgrades with auto-renewal are not: sell them for a fixed term instead.
- A member who closed the payment page still gets the group: 01Pay watches the network and tells the forum.
- No webhook address to set up: the add-on sends its own with every purchase.

## Minimum amounts

| Coin | Network | Invoices from |
|---|---|---|
| USDT, USDC | Polygon | $1 |
| USDT, USDC, BNB | BNB Smart Chain | $2 |
| USDT, USDC, SOL | Solana | $2 |
| USDC, ETH | Base | $1 / $2 |
| USDT | TRON (TRC-20) | $10 |
| BTC | Bitcoin Lightning | $1 |
| BTC | Bitcoin | $20 |
| LTC, DOGE, BCH, DASH | own networks | $5 |
| ETH | Ethereum | $20 |

The [full list of coins and networks](https://01pay.io/accept/) is on the site.

## When the purchase counts as paid

A member coming back to the site proves nothing, so the add-on does not rely on it:

- The webhook is signed with HMAC-SHA256. The add-on checks the signature and refuses a request older than five minutes.
- It then ignores the body and reads the payment from the API itself.
- The purchase closes only if the payment is confirmed, the number matches and the amount is not lower than required.
- A repeated webhook does not pay twice. Money that arrives after the time ran out is credited to your balance, and what to do with the purchase is up to you.

## If something does not work

| What happens | What to check |
|---|---|
| The payment button shows an error | The gateway address, the API key and its two permissions |
| The payment went through but the purchase did not close | Your site opens from the internet over https; the signing secret was copied in full |
| A coin is missing | The amount is at least the coin's minimum |

## FAQ

### Does it work with XenForo 1?

No, it needs version 2.2 or 2.3.

### Why is there no upload button in the add-ons list?

Archive uploads are turned off in the server settings. Copy the files by hand in that case.

### Can one profile be used for several upgrades?

Yes, tick the same payment profile in each account upgrade.

### Do I need to be a developer?

No. You upload the add-on, paste a key and a secret, and make a test payment.

### How much does it cost?

The add-on is free. 01Pay takes 0.4% of each credited payment. See [pricing](https://01pay.io/pricing/).

## Help

Bugs and ideas: open an issue, without API keys and customer data. Your account or a payment: [support@01pay.io](mailto:support@01pay.io). Vulnerabilities: see [SECURITY.md](SECURITY.md).

## More from 01Pay

- Shops: [WooCommerce](https://github.com/01pay-io/woocommerce-crypto-payment-gateway) · [PrestaShop](https://github.com/01pay-io/prestashop-crypto-payment-gateway) · [Magento 2](https://github.com/01pay-io/magento-2-crypto-payment-gateway) · [OpenCart](https://github.com/01pay-io/opencart-crypto-payment-gateway) · [Easy Digital Downloads](https://github.com/01pay-io/easy-digital-downloads-crypto-payment-gateway) · [Paid Memberships Pro](https://github.com/01pay-io/paid-memberships-pro-crypto-payment-gateway)
- Hosting billing: [WHMCS](https://github.com/01pay-io/whmcs-crypto-payment-gateway) · [Blesta](https://github.com/01pay-io/blesta-crypto-payment-gateway) · [WISECP](https://github.com/01pay-io/wisecp-crypto-payment-gateway) · [FOSSBilling](https://github.com/01pay-io/fossbilling-crypto-payment-gateway) · [Paymenter](https://github.com/01pay-io/paymenter-crypto-payment-gateway)
- Forums and game servers: [Invision Community](https://github.com/01pay-io/invision-community-crypto-payment-gateway) · [Azuriom](https://github.com/01pay-io/azuriom-crypto-payment-gateway)
- SDKs: [Node.js and TypeScript](https://github.com/01pay-io/crypto-payment-gateway-nodejs) · [Python](https://github.com/01pay-io/crypto-payment-gateway-python) · [PHP](https://github.com/01pay-io/crypto-payment-gateway-php) · [Laravel](https://github.com/01pay-io/crypto-payment-gateway-laravel) · [Go](https://github.com/01pay-io/crypto-payment-gateway-go) · [C# and .NET](https://github.com/01pay-io/crypto-payment-gateway-dotnet) · [Java and Kotlin](https://github.com/01pay-io/crypto-payment-gateway-java) · [Ruby](https://github.com/01pay-io/crypto-payment-gateway-ruby)
- Telegram bots: [Python](https://github.com/01pay-io/telegram-crypto-payments-python) · [Node.js](https://github.com/01pay-io/telegram-crypto-payments-nodejs)
- [MCP server for AI agents](https://github.com/01pay-io/crypto-payments-mcp-server) · [Postman collection](https://github.com/01pay-io/crypto-payment-api-postman)

## License

[MIT](LICENSE). Made by [01Pay](https://01pay.io). XenForo is a trademark of its owner, who is not affiliated with this add-on.
