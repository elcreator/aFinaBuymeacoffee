# aFinaBuymeacoffee

Buy Me a Coffee support and membership notifications for Evolution CMS, built on the aFina integration kernel.

## Button snippet

```
[[bmcButton? &slug=`your-page` &text=`Support me` &color=`#FFDD00`]]
```

Defaults come from `cms.settings.aFinaBuymeacoffee.button` (`slug`, `text`, `color`); snippet parameters override them.
Optional `&nonce=` is copied onto the inline loader script for a CSP that uses nonces.
The snippet needs no aFina connection.

- Without JavaScript the button is a plain link to `https://www.buymeacoffee.com/<slug>`. An invalid slug renders nothing.
- Before the visitor clicks, the page makes no request to any `*.buymeacoffee.com` host and sets no cookie.
- A click loads the Buy Me a Coffee widget script once. Dispatching a `bmc:consent` event on `document` (for example from
  a consent banner) loads it as well. If the script cannot be loaded, the link opens in a new tab.
- The loader is a few lines of inline script; no third-party code is bundled.

## Content Security Policy

The page itself needs only the inline loader: allow it with a nonce (`&nonce=`) or a hash of the script. Before a click
nothing else is required. Once the widget is loaded it needs, at least:

```
script-src  https://cdnjs.buymeacoffee.com
frame-src   https://www.buymeacoffee.com
connect-src https://*.buymeacoffee.com
img-src     https://*.buymeacoffee.com
style-src   'unsafe-inline'
```

The widget is third-party code and may change; check your browser console for further violations and allow only what it reports.
