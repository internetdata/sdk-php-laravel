# Changelog

What each release changed for you, newest first. Each line is a commit's summary, linked to its full description and diff.

## 3.0.0 - 2027-01-01

### Breaking changes

- Require PHP 8.3 and InternetData 4.0 to hide keys in Laravel dumps ([`1d9bd9b`](https://github.com/internetdata/sdk-php-laravel/commit/1d9bd9b6d57aee09282ddff80bcd259eb3ddf82c))

Read `$options->apiKey()` and `$options->baseUrl()` with parentheses. The [PHP migration guide](https://github.com/internetdata/sdk-php#upgrading-from-3x) covers sign-in methods, date types and required AS fields. Use `reverseIp` for the domains on a visitor's address. Handle `quota_exceeded` for a spent quota. The SDK no longer raises `CapReachedException`.

- Reject unknown Laravel settings when building the middleware ([`ae82516`](https://github.com/internetdata/sdk-php-laravel/commit/ae825160c207f9d14c7836f3a6b3fed7e5d2a29d))

Fix misspelled top-level keys in `config/internetdata.php`. The middleware now throws `InvalidArgumentException` and lists the keys it cannot use.

- Use the connection address when X-Forwarded-For is too short ([`e2fa5d2`](https://github.com/internetdata/sdk-php-laravel/commit/e2fa5d275d63e3d3b0e642f70cf3655dcfb6c2b0))

Before, the selector used the leftmost address when the header was too short. A visitor can supply that address. Now, when `X-Forwarded-For` is missing or has fewer entries than a positive `depth`, the middleware looks up the connection address and warns once.

Set `depth` to the number of entries your trusted proxies add. To check, send a request through all your proxies without supplying the header yourself. Count the entries your app receives. If `depth` is too high and the header is long enough, your app can select an address the visitor supplied without any warning. A shorter header can make every visitor look like your proxy, so a rule that blocks hosting networks could block everyone.

## 2.0.20 - 2027-01-01

### Fixes

- Require internetdata 3.10.3 to reject ambiguous base URLs ([`4ab790d`](https://github.com/internetdata/sdk-php-laravel/commit/4ab790d2ffc964430e848eef96acee3e1b33715a))
- Reject invalid retry counts in Laravel configuration ([`02a0eea`](https://github.com/internetdata/sdk-php-laravel/commit/02a0eea5068e86fb58d0b929b83bbf399bf7e706))
- Keep whole retry counts such as 03 and 2.0 and respect a supplied client ([`67d0f3c`](https://github.com/internetdata/sdk-php-laravel/commit/67d0f3cc38c197cee6c75a45b141af48cd30b583))

## 2.0.19 - 2026-12-30

### Fixes

- Require internetdata 3.10.2: any @ past a base URL's host refused, no key in JSON ([`732bd5f`](https://github.com/internetdata/sdk-php-laravel/commit/732bd5f678e0e2d0bcb4e772ca9aacd6cfa5529f))

## 2.0.18 - 2026-12-29

### Fixes

- Require internetdata 3.10.1: addresses with a port read, login slips refused ([`0dd9fed`](https://github.com/internetdata/sdk-php-laravel/commit/0dd9fed96105de046413984dca0382e9b0de7c27))

## 2.0.17 - 2026-12-28

### Features

- Require internetdata 3.10.0: a proxy's match, and more unusable base URLs refused ([`07a973d`](https://github.com/internetdata/sdk-php-laravel/commit/07a973d3bdec79a2f89a4945be678fc3bfd2836d))

## 2.0.16 - 2026-12-27

### Fixes

- Require internetdata 3.9.1: a base URL that cannot be used is refused ([`06b9a19`](https://github.com/internetdata/sdk-php-laravel/commit/06b9a19519c4337bcff6aa67b2cb8edd164749b7))

## 2.0.15 - 2026-12-26

### Features

- Require internetdata 3.9.0: a base URL that answers 404 is logged, and secrets stay out of errors ([`21f89fe`](https://github.com/internetdata/sdk-php-laravel/commit/21f89fe093d55e583ede74fcce1c453b0e487a6d))

### Fixes

- Read a blank timeout as the default, not as no time limit ([`6bd63b1`](https://github.com/internetdata/sdk-php-laravel/commit/6bd63b1962c311e9fab3464cd920a9150294b47c))
- Refuse a timeout that is no number rather than reading part of it ([`0e0613d`](https://github.com/internetdata/sdk-php-laravel/commit/0e0613dc09493d581a3d352f53c4804fe26b26c5))

## 2.0.14 - 2026-12-24

### Features

- Require internetdata 3.8.0: a lookup says when a crawler's agent was withheld ([`ab783f5`](https://github.com/internetdata/sdk-php-laravel/commit/ab783f56a5473580871e19ceccc6547959b5f243))

### Fixes

- Refuse an on_blocked that cannot be called when the middleware is built ([`a5f95ac`](https://github.com/internetdata/sdk-php-laravel/commit/a5f95ac40b0b5aebf57990651b38b023cb548e78))

## 2.0.13 - 2026-12-24

### Fixes

- Require internetdata/internetdata 3.7.1: the device poll sends no extra request at its deadline, and a signal no longer cuts its wait short ([`d4326eb`](https://github.com/internetdata/sdk-php-laravel/commit/d4326eb6915d6e63828ab0e8dedeb30cd215a6f8))

## 2.0.12 - 2026-12-24

### Features

- Require internetdata 3.7.0: a refused key and a failed lookup are logged, and a long User-Agent no longer gets past a block ([`26ddf99`](https://github.com/internetdata/sdk-php-laravel/commit/26ddf99752463ad1e03b715588e6764ef7b998fa))

### Fixes

- Selectors::header() and Selectors::xff() work with config:cache ([`ae70b75`](https://github.com/internetdata/sdk-php-laravel/commit/ae70b75d93e3afd81a8f00471170ee532030027f))

## 2.0.11 - 2026-12-23

### Fixes

- Require internetdata 3.6.3: the middleware warns once of a non-public client address, whatever the address ([`fe84c40`](https://github.com/internetdata/sdk-php-laravel/commit/fe84c40c5e88a5510332ed5a271618f74fabe8ed))
- README: an address using no key has its own quota too ([`6d34e27`](https://github.com/internetdata/sdk-php-laravel/commit/6d34e27a4c0cc4fa39faf2a78fbe04223de14d39))

## 2.0.10 - 2026-12-21

### Fixes

- Require internetdata 3.6.2: a NaN bound is refused when built, and 12 more named crawlers ([`7c51509`](https://github.com/internetdata/sdk-php-laravel/commit/7c51509abed8f6053e18329a627c8638342475c8))

## 2.0.9 - 2026-12-19

### Fixes

- Require internetdata 3.6.1: guzzle and psr7 past their security fixes, and 13 more named crawlers ([`230566b`](https://github.com/internetdata/sdk-php-laravel/commit/230566b4d229b85272ea8d6d7d34947c6136ad19))

## 2.0.8 - 2026-12-16

### Features

- Require internetdata 3.6.0: IP Place's isPlace and place, and 9 more named crawlers ([`4440710`](https://github.com/internetdata/sdk-php-laravel/commit/4440710b53fb69f3f4b4686ac829b8e682c8275b))

## 2.0.7 - 2026-12-11

### Features

- Require internetdata 3.5.0: ip_ranges.domains and a range's domain, and 9 more named crawlers ([`386df66`](https://github.com/internetdata/sdk-php-laravel/commit/386df6660671f4754d01717c51a50a32d6915a1f))

## 2.0.6 - 2026-12-10

### Fixes

- Warn of a config key the middleware does not read, naming the nearest one ([`d6c17a0`](https://github.com/internetdata/sdk-php-laravel/commit/d6c17a0e3a50f5e0c6be67d81f94bb5e5f3be5d6))

## 2.0.5 - 2026-12-08

### Fixes

- Require internetdata 3.4.1: allowBots sends the User-Agent of 36 more named crawlers ([`9233214`](https://github.com/internetdata/sdk-php-laravel/commit/92332148b22f41f1ec6085a694c3605f92284c2c))
- Warnings are given once an hour across requests: README, config and a test ([`0121741`](https://github.com/internetdata/sdk-php-laravel/commit/0121741feef60c86cb3ed8932e455f49ecf9bc24))

## 2.0.4 - 2026-12-07

### Features

- Require internetdata 3.4.0: a spent quota's 429 is logged once a minute ([`cfaff48`](https://github.com/internetdata/sdk-php-laravel/commit/cfaff489a531807cac94879e863137afbfb73c3d))

## 2.0.3 - 2026-12-05

### Features

- Require internetdata 3.3.0: isIspproxy and ispproxy ([`17e45ff`](https://github.com/internetdata/sdk-php-laravel/commit/17e45fff2163d3f14f2534fab67211b67db298d9))

### Fixes

- Read every X-Forwarded-For line as one list ([`6dc5183`](https://github.com/internetdata/sdk-php-laravel/commit/6dc5183d5db06a0f96634216d7780cdd179238b2))
- Docs: a free key answers the basics on its quota ([`4732e8a`](https://github.com/internetdata/sdk-php-laravel/commit/4732e8a4290a1069ecc6f15b9bc95156a78ed50d))

## 2.0.2 - 2026-12-03

### Features

- Require internetdata 3.2.0: reverse_ip, reverse_asn, reverse_ns, reverse_mx and a domain's company ([`1cc94e0`](https://github.com/internetdata/sdk-php-laravel/commit/1cc94e04d2042949e046eae6bf7486a9f2a330f4))

## 2.0.1 - 2026-11-30

### Features

- Require internetdata/internetdata 3.1.0: a vocabulary value the API adds reads as served ([`11c67aa`](https://github.com/internetdata/sdk-php-laravel/commit/11c67aa58ff203bd89609583f48516e79ceb5d15))

## 2.0.0 - 2026-11-29

### Breaking changes

- Require internetdata/internetdata 3.0.0: a capped lookup fails open and is logged, an absent member reads null ([`0b62047`](https://github.com/internetdata/sdk-php-laravel/commit/0b62047b7b36c54cfc04cf77ddb17f4e615f9804))

## 1.1.4 - 2026-11-29

### Features

- Require internetdata/internetdata 2.21.0: an answer without the company and abuse contact reads ([`24ff757`](https://github.com/internetdata/sdk-php-laravel/commit/24ff757484a844c1b045e67a7792b9e4ad74b7d4))

### Fixes

- README: what a lookup without a key answers ([`d0d776c`](https://github.com/internetdata/sdk-php-laravel/commit/d0d776c21827f840f838d22935ed5858aac7502e))

## 1.1.3 - 2026-11-28

### Features

- Require internetdata/internetdata 2.20.0: allowBots sends only a crawler's User-Agent, at most four an address ([`a361f52`](https://github.com/internetdata/sdk-php-laravel/commit/a361f52403bb6fe8f56aa5dded6cf2b8592af146))

## 1.1.2 - 2026-11-27

### Features

- Require internetdata/internetdata 2.19.0: a keyless answer reads without the AS's type ([`03a92fa`](https://github.com/internetdata/sdk-php-laravel/commit/03a92fa365a17528f55714fbd6b21095459fceec))

## 1.1.1 - 2026-11-26

### Features

- Require internetdata/internetdata 2.18.0: a keyless answer reads without the bot, carrier, satellite and service flags ([`7916272`](https://github.com/internetdata/sdk-php-laravel/commit/7916272f3864d69ca3851781aa84a4473fa498a2))

## 1.1.0 - 2026-11-25

### Features

- Add allow_bots on internetdata/internetdata 2.17.0: let a verified crawler through ([`25e3df9`](https://github.com/internetdata/sdk-php-laravel/commit/25e3df91e1389057424318cbecaa8601489f8ba8))

## 1.0.8 - 2026-11-24

### Features

- Require internetdata/internetdata 2.16.0: a condition matches a list member's elements ([`ffa1188`](https://github.com/internetdata/sdk-php-laravel/commit/ffa1188d3a9f1eeda0e7e21e80972e10c2c477d3))

## 1.0.7 - 2026-11-23

### Fixes

- Require internetdata/internetdata 2.15.1, on spec 2026.11.22 ([`64b1cf2`](https://github.com/internetdata/sdk-php-laravel/commit/64b1cf2fbad2e7df887800690a5da4116c9214b6))

## 1.0.6 - 2026-11-22

### Fixes

- Require internetdata/internetdata 2.15.0, which reads is_bot and the bot row ([`9b20cfe`](https://github.com/internetdata/sdk-php-laravel/commit/9b20cfe2fd320305e71bb31fbb31e0b63f784010))
- README: a condition on isBot, which works on every plan ([`dd3aa3a`](https://github.com/internetdata/sdk-php-laravel/commit/dd3aa3ad276bfeccce0d47a95adaf7ff3693dbf2))

## 1.0.5 - 2026-11-20

### Fixes

- Say rate limit where the config named a per-minute one ([`f6648d5`](https://github.com/internetdata/sdk-php-laravel/commit/f6648d5d4c1bfb54258db096bfc85a721379328e))

## 1.0.4 - 2026-11-20

### Fixes

- Require internetdata 2.14.0: a paid domain answer's hosting, home page and linking domains ([`9beb399`](https://github.com/internetdata/sdk-php-laravel/commit/9beb3997a1c4e4874368713ea5890d9c437a632c))

## 1.0.3 - 2026-11-20

### Fixes

- Require internetdata 2.13.3: the spec re-pinned to 2026.11.20 ([`e151ebe`](https://github.com/internetdata/sdk-php-laravel/commit/e151ebe46f7ee482beb757ea1e21da3fcb63fb0c))

## 1.0.2 - 2026-11-19

### Fixes

- Require internetdata 2.13.2: a reduced answer is cached a minute at most ([`4db4487`](https://github.com/internetdata/sdk-php-laravel/commit/4db4487eded29521f8e2e797b886e626f23091a2))

## 1.0.1 - 2026-11-19

### Fixes

- Require internetdata 2.13.1: cap_reached on a paid answer past its overage cap ([`79555e6`](https://github.com/internetdata/sdk-php-laravel/commit/79555e6ceb77307a54ae88a76f1ebc0fcde45e2d))

## 1.0.0 - 2026-11-14

### Features

- Attach the visitor's InternetData record to every request, read with `InternetDataMiddleware::lookup($request)`: the location, the network and the company behind the address, and the anonymity and hosting flags your plan serves ([`2e346ba`](https://github.com/internetdata/sdk-php-laravel/commit/2e346badfe58b23045ea814dd65bfd6f967440c7))
- Refuse a request with a `block_condition` in `config/internetdata.php`, written in the shape of a result, by country, network type, anonymity or any other member, with 403 or an `on_blocked` of your own ([`2e346ba`](https://github.com/internetdata/sdk-php-laravel/commit/2e346badfe58b23045ea814dd65bfd6f967440c7))
- Choose where the client address comes from: `$request->ip()` by default, which honours `TrustProxies`, `Selectors::xff()`, `Selectors::header()` for a header your edge writes, or a callable of your own ([`2e346ba`](https://github.com/internetdata/sdk-php-laravel/commit/2e346badfe58b23045ea814dd65bfd6f967440c7))
- Keep answers in your app's default cache store for an hour, so a returning visitor costs nothing under PHP-FPM; `cache_store` names another store or turns it off ([`2e346ba`](https://github.com/internetdata/sdk-php-laravel/commit/2e346badfe58b23045ea814dd65bfd6f967440c7))
- Fail open on any lookup failure unless `fail_closed` is set, with a 2.5 s bound and no retry by default ([`2e346ba`](https://github.com/internetdata/sdk-php-laravel/commit/2e346badfe58b23045ea814dd65bfd6f967440c7))
