# Contributing

Thank you for helping. Bug reports, questions and pull requests are all welcome.

## Before you start

For anything larger than a small fix, [open an issue](https://github.com/usedataplot/dataplot-php/issues) first,
so nobody works on something that cannot be merged.

DataPlot is developed in a private repository, and each release is copied here as one commit. So a pull
request is not merged with the button: we bring your change over, credit you in the commit, and it
appears here with the next release. We tell you in the pull request when that happens.

## Work on it

You need PHP 8.1 or later and [Composer](https://getcomposer.org).

```sh
composer install
composer check   # types and tests
```

| Where |  |
|---|---|
| `DataPlot.php`, `Client.php`, `Person.php` | What people call |
| `Event.php` | What an event may hold, and copying it |
| `Sender.php` | Sending, and what to do when that fails |
| `example/index.php` | A small page to try a change in |

## What we look for

- **It never breaks the app that uses it.** Public methods do not throw, and nothing waits on the
  network.
- **It collects nothing by surprise.** It sends what it is given, and nothing about the server.
- **All SDKs behave the same.** The cases in [`tests/protocol`](tests/protocol) run against
  every SDK, in every language, and against the server.
- **No dependencies.**
- **Plain words.** Names and comments say what something is for. A comment explains why, not what.
- **A test** for every change in behavior.
