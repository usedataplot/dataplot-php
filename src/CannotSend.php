<?php

declare(strict_types=1);

namespace DataPlot;

/**
 * Something that would only be refused by the server. Never leaves the SDK.
 *
 * @internal
 */
final class CannotSend extends \Exception
{
}
