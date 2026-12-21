<?php

namespace XeVault;

/** An item was changed since the page read it: the page reloads the vault and asks again (HTTP 409). */
final class Stale extends \RuntimeException
{
}
