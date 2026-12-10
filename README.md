# Secure HTTPS by FriendsOfFlarum

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/fof/secure-https.svg)](https://packagist.org/packages/fof/secure-https)

A [Flarum](https://flarum.org/) extension. Changes all images in post content using HTTP to HTTPS.

## Your forum **must** be accessible via `https` before this extension is activated.

### Image proxy

With **Proxy images through HTTPS** enabled, the forum fetches the `http://` images in posts itself and serves them from its own address. `https://` images, and `http://` images on the forum's own host, load directly over https, so those image hosts see visitors' IP addresses. The proxy only fetches:

- URLs the forum signed when it rendered a post (a signature stays valid after the post is edited or deleted);
- URLs on the standard ports (80 and 443), from hosts that resolve to public addresses, following at most 3 redirects;
- PNG, JPEG, GIF, WebP, AVIF, BMP and ICO images up to 10 MB, within 10 seconds of transfer. SVG is not proxied, because it can carry scripts.

The proxy needs PHP's `curl` extension, built with libcurl 7.49 or later. Without it, proxied images aren't served.

### Installation

Install with composer:

```sh
composer require fof/secure-https:"*"
```

### Updating

```sh
composer update fof/secure-https
php flarum cache:clear
```

### Links

- [Packagist](https://packagist.org/packages/fof/secure-https)
- [GitHub](https://github.com/FriendsOfFlarum/secure-https)

An extension by [FriendsOfFlarum](https://github.com/FriendsOfFlarum).
