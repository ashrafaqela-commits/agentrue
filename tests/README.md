# Tests

Plain PHP, no WordPress install needed. The bootstrap stubs the few WordPress functions the classes use.

```
php tests/test-signatures.php   # Web Bot Auth and Visa TAP: legacy and RFC 9421 forms, replay, tampering
php tests/test-features.php     # CAPTCHA integrations, order meta, impostor report, search check
```

Needs PHP 7.4+ with the sodium extension.
