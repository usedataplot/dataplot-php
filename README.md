<p align="center">
  <a href="https://github.com/usedataplot/dataplot-php">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/usedataplot/dataplot-php/main/.github/assets/logo-on-dark.png">
      <img alt="DataPlot" src="https://raw.githubusercontent.com/usedataplot/dataplot-php/main/.github/assets/logo-on-light.png" width="260">
    </picture>
  </a>
</p>

<h1 align="center">DataPlot for PHP</h1>

<p align="center">Record what happens in your backend, such as payments and jobs.<br>For Laravel, Symfony, WordPress and any other PHP.</p>

<p align="center">
  <a href="https://github.com/usedataplot/dataplot-php/actions/workflows/ci.yml"><img alt="Tests" src="https://img.shields.io/github/actions/workflow/status/usedataplot/dataplot-php/ci.yml?branch=main&style=flat-square&label=tests&labelColor=1f2937"></a>
  <a href="https://github.com/usedataplot/dataplot-php"><img alt="No dependencies" src="https://img.shields.io/badge/dependencies-0-5e6ad2?style=flat-square&labelColor=1f2937"></a>
  <a href="https://github.com/usedataplot/dataplot-php/blob/main/LICENSE"><img alt="MIT license" src="https://img.shields.io/badge/license-MIT-5e6ad2?style=flat-square&labelColor=1f2937"></a>
</p>

> **Early days.** DataPlot is in development and not open to everybody yet. Until 1.0, a new minor version
> may change the API. The [changelog](https://github.com/usedataplot/dataplot-php/blob/main/CHANGELOG.md) says what to do then.

- **Made for many people at once.** Every event says who it is about, so requests never mix.
- **Out of the way.** Events are sent in batches at the end of the request, and nothing throws.
- **Reliable.** Failed requests are retried, and events are never counted twice.
- **No dependencies.** Only the extensions `curl` and `json`. Needs PHP 8.1 or later.

## Install

```sh
composer config repositories.dataplot vcs https://github.com/usedataplot/dataplot-php
composer require usedataplot/dataplot-php:^0.1
```

## Quick start

The key and the host are on the setup page of your project.

```php
<?php

use DataPlot\DataPlot;

DataPlot::initialize(getenv('DATAPLOT_KEY'), 'https://…');

DataPlot::person('user_123')->track('invoice_paid', ['amount' => 49]);
```

Events are sent at the end of the request. With PHP-FPM, Laravel and Symfony have given the visitor their page
by then. Elsewhere, call `fastcgi_finish_request()` when the page is done, or they wait for it. A worker that
never ends, such as a queue, sends events as it goes.

There is a [small page](https://github.com/usedataplot/dataplot-php/blob/main/example/index.php) to try it in.

## Who did it

A server works for many people at once, so every event says who it is about.

```php
$who = DataPlot::person(
    userId: $user->id,
    ip: $_SERVER['REMOTE_ADDR'],
    userAgent: $_SERVER['HTTP_USER_AGENT'] ?? null,
);
$who->track(name: 'Checkout completed', description: 'The payment went through');
```

`ip` and `userAgent` are the person's, not your server's. DataPlot reads the country, browser and system from
them, and stores the address itself only if the project's data policy says so.

**Consent is yours to check here.** A server cannot ask anybody, so track only what you may.
Somebody whose country is not known gets the project's rules for Europe.

## Methods

| Method | Does |
|---|---|
| `DataPlot::person(userId, anonymousId, ip, userAgent)` | Who the next events are about |
| `->track(event, properties)` | Records an event. Or by name: `->track(name: …, description: …, properties: …)` |
| `->identify(userId, traits)` | Says more about them |
| `->group(groupId, traits)` | Puts them in a group |
| `->reset()` | Forgets who they are, to use the object for somebody else |
| `DataPlot::flush()` | Sends everything waiting now |
| `DataPlot::shutdown()` | Sends what is left and stops |
| `DataPlot::configure(flushAt: 50)`, `DataPlot::debug()` | Changes options, or logs what the SDK does |

`new DataPlot\Client($apiKey, $host)` gives a client of your own, with the same methods.

## Options

Give them by name: `DataPlot::initialize($key, $host, flushAt: 50)`.

| Option | Default |  |
|---|---|---|
| `apiKey` | required | A project's write key. It can only send events |
| `host` | required | The address events are sent to. The setup page in DataPlot shows yours |
| `blocked` | none | Properties with these names never leave your server, at any depth |
| `context` |  | Sent with every event, such as `app_version` |
| `flushAt` | `20` | Send once this many events are waiting (at most 500) |
| `flushInterval` | `5` seconds | Send waiting events after this long |
| `maxQueueSize` | `1000` | Most events kept while offline; the oldest are dropped first |
| `timeout` | `3` seconds | Give up on a request after this long and retry it |
| `debug` | `false` | Log what the SDK does |

## How it sends

- Sends batches of up to 500 events to `POST {host}/v1/events`.
- Retries `5xx`, `408`, `429` (after `Retry-After`) and network errors with a short wait, at most three times,
  keeping each event's `event_id` so the server can deduplicate. `413` splits the batch, `401` stops
  sending until `configure` gives a new key, `402` drops the batch and pauses for five minutes, and
  other `4xx` drop it.
- PHP cannot work in the background. After a failure nothing is sent for 30 seconds, so a server that is
  down does not slow you down with every event. Waiting events are only in memory.

## Other platforms

There are SDKs for [browsers](https://github.com/usedataplot/dataplot-web),
[Node.js](https://github.com/usedataplot/dataplot-server),
[Python](https://github.com/usedataplot/dataplot-python),
[Go](https://github.com/usedataplot/dataplot-go), [Ruby](https://github.com/usedataplot/dataplot-ruby),
[Java](https://github.com/usedataplot/dataplot-java),
[.NET](https://github.com/usedataplot/dataplot-dotnet), [React
Native](https://github.com/usedataplot/dataplot-react-native),
[Swift](https://github.com/usedataplot/dataplot-swift),
[Kotlin](https://github.com/usedataplot/dataplot-kotlin),
[Flutter](https://github.com/usedataplot/dataplot-flutter),
[Unity](https://github.com/usedataplot/dataplot-unity) and [Unreal
Engine](https://github.com/usedataplot/dataplot-unreal) too.

## Help and contributing

Found a bug, or missing something? [Open an issue](https://github.com/usedataplot/dataplot-php/issues).
Pull requests are welcome: [how to contribute](https://github.com/usedataplot/dataplot-php/blob/main/CONTRIBUTING.md).
What changed in each version is in the [changelog](https://github.com/usedataplot/dataplot-php/blob/main/CHANGELOG.md).

## License

[MIT](https://github.com/usedataplot/dataplot-php/blob/main/LICENSE)
