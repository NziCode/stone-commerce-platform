<?php
declare(strict_types=1);

require __DIR__ . '/../RefreshPilot.php';

$old = '<p>text &lt;script&gt; &amp; B04C-000000</p>';
$new = RefreshPilot::renderFixture($old, 0, 1);
if ($new !== '<p>text &lt;script&gt; &amp; B04C-000001</p>') {
    throw new RuntimeException('Unexpected fixture-token behavior');
}
try {
    RefreshPilot::renderFixture($old, 0, 1000000);
    throw new LogicException('Expected out-of-range rejection');
} catch (InvalidArgumentException $expected) {
    echo "PASS: only the safe fixed-width token changes; arbitrary description refresh unsupported\n";
}
