# Agentrue

Free WooCommerce plugin that checks whether an AI shopping agent is real.

Anyone can set their user agent to "ChatGPT-User". The real agents (ChatGPT agent, Google's agent, and agents registered with Visa) sign their requests. Agentrue checks those signatures on your own server, labels every order as verified, forged or a normal customer, and lets verified agents get past your CAPTCHA while fakes still hit it.

- Website: https://getagentrue.com
- WordPress.org: https://wordpress.org/plugins/agentrue/
- Try it without installing: [Live Preview](https://playground.wordpress.net/?blueprint-url=https://wordpress.org/plugins/wp-json/plugins/v1/plugin/agentrue/blueprint.json) (opens a throwaway WordPress with WooCommerce and Agentrue, takes about a minute to load)

![Agent traffic screen](.wordpress-org/screenshot-1.png)

## What it does

- Verifies [Web Bot Auth](https://datatracker.ietf.org/wg/webbotauth/about/) signatures (HTTP Message Signatures, RFC 9421, Ed25519) against each operator's published key directory.
- Verifies the [Visa Trusted Agent Protocol](https://developer.visa.com/capabilities/trusted-agent-protocol/overview), both browse and pay signatures, Ed25519 and RSA-PSS.
- Catches replayed requests. A signed checkout can only be used once.
- Adds an Agent column to the WooCommerce orders list and a note on each order.
- Lets verified agents skip Simple Cloudflare Turnstile and Turnstile CAPTCHA for WooCommerce. Everyone else still gets the challenge.
- Shows a small funnel per agent: visits, cart adds, checkout attempts, orders, revenue, and what stopped them.
- Monitor mode by default. Nothing is blocked until you switch to Enforce.

No account, no API key, no third-party service in the middle. The only outside calls are to fetch the operators' public keys, and those are cached.

## How the check works

1. An agent sends `Signature`, `Signature-Input` and `Signature-Agent` headers.
2. Agentrue fetches the public keys from the operator's `/.well-known/http-message-signatures-directory` (or Visa's JWKS) and caches them for an hour.
3. It rebuilds the signature base from the request and verifies it, checks the time window, and remembers the nonce so the same request can't be sent twice.
4. The result is attached to the request, the cart and the order.

Other plugins can ask too:

```php
if ( function_exists( 'agentrue_is_verified_agent' ) && agentrue_is_verified_agent() ) {
    // skip your own bot challenge here
}
```

## Install

From your WordPress admin: Plugins > Add New, search for "Agentrue". Or download the zip from WordPress.org.

To run this repo directly, copy the folder into `wp-content/plugins/agentrue` and activate it. Needs WordPress 6.5+, WooCommerce, PHP 7.4+ with the sodium extension (it's on by default on most hosts).

## Known gaps

- Mastercard Agent Pay isn't supported yet because there's no public key directory for merchants.
- Replay checks skip plain GET requests that don't carry a nonce, since browsing pages repeat a lot.

## Contributing

Bug reports and pull requests are welcome. You can also write to ashraf@getagentrue.com. If an agent operator you care about signs requests and isn't recognised, open an issue with a link to their key directory.

The WordPress.org release is the source of truth for versions. Changes land here first and get tagged when they ship.

## License

GPL-2.0-or-later, same as WordPress. See [LICENSE](LICENSE).
