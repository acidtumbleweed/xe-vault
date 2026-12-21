<?php

/* The little test harness tests/run.php and tests/web.php share. */

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try
    {
        $fn();
        $passed++;
        echo "ok   $name\n";
    }
    catch (\Throwable $e)
    {
        $failed++;
        echo "FAIL $name\n     " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function ok(bool $v, string $what = ''): void
{
    if (!$v)
        throw new \RuntimeException("not true: $what");
}
function same(mixed $want, mixed $got, string $what = ''): void
{
    if ($want !== $got)
        throw new \RuntimeException("$what\n     want " . json_encode($want) . "\n     got  " . json_encode($got));
}
function rejected(callable $fn, string $words, ?string $class = null): void
{
    try
    {
        $fn();
    }
    catch (\Throwable $e)
    {
        if (stripos($e->getMessage(), $words) === false)
            throw new \RuntimeException('wrong error: ' . $e->getMessage());
        if ($class !== null && !($e instanceof $class))
            throw new \RuntimeException('wrong kind of error: ' . get_class($e));
        return;
    }
    throw new \RuntimeException("expected an error about \"$words\"");
}

