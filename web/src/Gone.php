<?php

namespace XeVault\Web;

/** A pending sign-in's second step is over (the code ran out, or was missed too often): start the sign-in again. The page gets {error, gone: true}. */
final class Gone extends \InvalidArgumentException
{
}
