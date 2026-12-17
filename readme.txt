=== Agentrue – Verified AI Agents for WooCommerce ===
Contributors: ashrafaqela
Tags: woocommerce, ai agents, bot verification, web bot auth, fraud
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Check that AI shopping agents are who they say they are, let the real ones through your CAPTCHA, and see how far each agent gets toward an order.

== Description ==

AI assistants now browse and buy for shoppers. The catch is that a user agent is just text. Any bot can send "ChatGPT-User" and look like an AI agent.

The real agents sign their requests. ChatGPT agent and Google agent use Web Bot Auth (HTTP Message Signatures, RFC 9421) with keys published on their own domain. Agents registered with Visa use the Visa Trusted Agent Protocol, which is built on the same standard. Agentrue checks these signatures on your own WordPress server. No account, and no third party sees your traffic.

= What it does =

* Verifies Web Bot Auth signatures against the operator's published key directory. ChatGPT agent and Google agent are trusted out of the box, and you can add other operators.
* Verifies Visa Trusted Agent Protocol signatures (agent-browser-auth and agent-payer-auth) against Visa's published key set. Both Ed25519 and RSA-PSS keys work, and the 8 minute window from the spec is enforced. Signatures in Visa's reference format and in the strict RFC 9421 format are both accepted.
* Stops replays. A signed request that adds to cart or pays can be used once. If someone captures it and sends it again, it is marked as a replay (and blocked in Enforce mode).
* Lets verified agents past CAPTCHA. Works with Simple Cloudflare Turnstile, Turnstile CAPTCHA for WooCommerce, reCAPTCHA for WooCommerce and hCaptcha for WP. Unsigned and forged requests still get the challenge.
* Shows an agent funnel for the last 30 days: visits, cart adds, checkout attempts, orders and revenue per agent, plus the most common reason checkouts failed (for example a CAPTCHA or a required field).
* Labels every order as Verified agent, Forged signature, Replayed request or Unsigned impostor. You get an Agent column in the orders list (HPOS and legacy), a box on each order and an order note.
* Keeps "placed by a verified agent" apart from "referred by an AI answer". The first is software buying for someone, the second is a person who clicked through from ChatGPT and bought. They mean different things for fraud review, refunds and disputes.
* Shows who tried to pass as an agent: unsigned impostors, forged and replayed signatures, grouped by the name they used.
* Monitor or Enforce. Monitor logs everything and blocks nothing. Enforce blocks forged and replayed requests, and can block unsigned "AI agents" at checkout.
* Counts AI crawlers such as GPTBot and ClaudeBot separately, so they are not mistaken for impostors.
* Self-test button that proves verification works on your server, including the replay check.
* Readiness check that tries your store search the way an agent types ("waterproof boots under 150") and tells you if it comes back empty.

Try it without installing: use the Live Preview button on this page. The source is on GitHub: https://github.com/ashrafaqela-commits/agentrue

Guides and more about the plugin: https://getagentrue.com/

Developers can call `agentrue_is_verified_agent()` to treat verified agents differently anywhere else. Filters: `agentrue_should_block`, `agentrue_pre_directory_keys`, `agentrue_tap_jwks_urls`. Action: `agentrue_order_tagged` ($order, $classification).

Order meta other plugins can read: `_agentrue_status` (verified, invalid, replayed, impostor_ua…), `_agentrue_agent_host` (the Signature-Agent host, for example chatgpt.com), `_agentrue_keyid`, `_agentrue_verified_at` (ISO 8601, verified orders only), `_agentrue_intent` (browse or pay) and `_agentrue_source` (agent_placed or ai_referral).

The plugin also includes agent readiness checks for your product data, a product feed, an optional llms.txt and simple AI referral sales reporting.

= Limitations =

* Only agents that sign their requests can be verified. Unsigned tools show up as unsigned.
* Mastercard Agent Pay is not supported yet, because Mastercard has not published a public key directory for merchants.
* Web Bot Auth requests that only read pages (GET) are not checked for replays, because some agents reuse a signature while browsing. Anything that changes the cart or places an order is checked.
* AI agent orders are still a small share of online sales. Monitor mode lets you see your own numbers before you block anything.

== External services ==

Agentrue downloads public keys so it can check the signatures on requests from AI agents. It only does this when a signed request arrives, and it caches the keys for about an hour. Each download is a plain HTTPS GET from your server. No visitor, customer or order data is sent. The service sees your server's IP address and a standard WordPress user agent.

ChatGPT agent (OpenAI). When a request is signed by `https://chatgpt.com`, Agentrue fetches `https://chatgpt.com/.well-known/http-message-signatures-directory`. Terms: https://openai.com/policies/terms-of-use Privacy: https://openai.com/policies/privacy-policy

Google agent (Google). When a request is signed by `https://agent.bot.goog`, Agentrue fetches `https://agent.bot.goog/.well-known/http-message-signatures-directory`. Terms: https://policies.google.com/terms Privacy: https://policies.google.com/privacy

Visa Trusted Agent Protocol (Visa). When a request carries a signature tagged agent-browser-auth or agent-payer-auth, Agentrue fetches Visa's key set at `https://mcp.visa.com/.well-known/jwks`. You can turn this off in Settings. Terms: https://developer.visa.com/terms Privacy: https://corporate.visa.com/en/legal/global-privacy-notice.html

Operators you add yourself. If you add operators in Settings, or turn on "Verify any operator", Agentrue fetches those operators' key directories the same way. Each one is run by that operator under its own terms and privacy policy.

No other external service is used.

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WooCommerce > Agentrue and click "Run verification self-test".
3. Leave it on Monitor for a week and look at the Agent traffic tab.
4. When the numbers look right, switch to Enforce in Settings.

== Frequently Asked Questions ==

= Will this block search engines or normal visitors? =
No. Only requests that carry an agent signature or claim to be an AI shopping agent are checked. Browsers and search engines are not affected, and Monitor mode blocks nothing.

= Does it need an account or API key? =
No. Everything runs on your server.

= Which agents can be verified? =
ChatGPT agent, Google agent, agents registered with Visa's Trusted Agent Protocol, and any other operator that publishes a Web Bot Auth key directory you add in Settings.

= My checkout has a CAPTCHA. Will agents get stuck? =
Unsigned ones will, same as now. Verified agents skip Simple Cloudflare Turnstile, Turnstile CAPTCHA for WooCommerce, reCAPTCHA for WooCommerce and hCaptcha for WP. For other CAPTCHA plugins, check `agentrue_is_verified_agent()` in your own code. The readiness check tells you if your CAPTCHA plugin is one Agentrue can't work with. The agent funnel shows you when a CAPTCHA is what stopped an agent.

= How do I allow ChatGPT agent on my WooCommerce store? =
Install Agentrue and leave it on Monitor. ChatGPT agent signs its requests with Web Bot Auth, and Agentrue checks that signature against OpenAI's published keys on your own server. Verified requests are labeled and can skip your CAPTCHA, so the agent can finish checkout. If you also use Cloudflare, Akamai or another firewall, make sure it doesn't block the agent before the request reaches WordPress.

= How do I know a request really comes from ChatGPT and not a bot pretending? =
Look at the Agent traffic tab. A real ChatGPT agent request shows as Verified agent. A request that only says "ChatGPT-User" in its user agent, with no valid signature, shows as Unsigned impostor. A signature that doesn't match shows as Forged signature.

= How do I add the Visa Trusted Agent Protocol to WooCommerce? =
It's on by default. Agentrue reads the agent-browser-auth and agent-payer-auth signatures, checks them against Visa's published key set, enforces the 8 minute window and rejects reused nonces. You can turn it off under Settings.

= Which of my orders came from AI agents? =
Open WooCommerce > Orders. The Agent column shows Verified agent, Forged signature, Replayed request or Unsigned impostor for each order, and each order has a note with the details. The Agent traffic tab shows the same numbers per agent for the last 30 days.

= Does this change my checkout rate limits? =
No. Agentrue only lets verified agents skip the CAPTCHA step. Any rate limiting you have on add-to-cart or checkout still applies to them like any other visitor, and each signed request that changes something can be used only once.

= What's the difference between an AI referral and an agent order? =
An AI referral is a person who found you through ChatGPT or another assistant, clicked through and bought. An agent order was placed by the assistant's software on the person's behalf. Agentrue keeps them apart in the AI sales tab and on each order.

= Where is the source code? =
On GitHub: https://github.com/ashrafaqela-commits/agentrue. Bug reports and pull requests are welcome there or in the support forum.

== Screenshots ==

1. Agent traffic: funnel per agent, verified, forged and replayed requests.
2. Orders list with the Agent column.
3. Settings: mode, trusted operators, Visa Trusted Agent Protocol and CAPTCHA.

== Changelog ==

= 0.3.0 =
* New: verified agents skip reCAPTCHA for WooCommerce and hCaptcha for WP, as well as the two Turnstile plugins.
* New: Visa Trusted Agent Protocol and Web Bot Auth signatures are accepted in the strict RFC 9421 form (lowercase keyid, canonical parameters) as well as Visa's reference form, so verification keeps working as agents update. The agent-payment-auth tag is treated like agent-payer-auth.
* New: orders store the agent host, key id and verification time under documented meta keys, and fire the agentrue_order_tagged action.
* New: the AI sales tab separates orders placed by a verified agent from people referred by an AI answer.
* New: "Who tried to pass as an agent" report on the Agent traffic tab.
* New: readiness check that tries your store search with a shopper-style phrase.
* Improved: the CAPTCHA readiness check passes when your CAPTCHA plugin lets verified agents through, and names the plugin when it doesn't.
* Improved: the self-test also checks the RFC 9421 signature form.

= 0.2.2 =
* Plugin website: getagentrue.com, with guides on letting AI agents shop your store.
* Contact email for questions and Pro: ashraf@getagentrue.com.

= 0.2.1 =
* More answers in the FAQ: allowing ChatGPT agent, spotting impostors, Visa Trusted Agent Protocol and finding agent orders.
* Link to the public GitHub repository.
* Live Preview on WordPress.org.

= 0.2.0 =
* New: Visa Trusted Agent Protocol verification (Ed25519 and RSA-PSS keys, 8 minute window, nonce check).
* New: replay protection for signed requests that change the cart or place an order.
* New: verified agents skip Simple Cloudflare Turnstile and Turnstile CAPTCHA for WooCommerce.
* New: agent funnel with visits, cart adds, checkout attempts, orders, revenue and failure reasons.
* New: Google agent is a trusted operator by default.
* AI crawlers (GPTBot, ClaudeBot and others) are counted as crawlers instead of impostors.
* X-Agentrue header on Store API responses for verified agents.
* Tested with WooCommerce 11.3.

= 0.1.1 =
* Stricter sanitization of request data.
* Removed the experimental agent checkout endpoints.
* Clearer external services documentation.

= 0.1.0 =
* First release.
