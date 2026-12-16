<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Yuai.php';

use Yuai\Host;
use Yuai\Source;
use Yuai\Yuai;

/** @param array<int, array<string, mixed>> $nodes */
function collectText(array $nodes): string
{
    $parts = [];
    foreach ($nodes as $n) {
        if (($n['kind'] ?? '') === 'text') {
            $parts[] = (string) ($n['text'] ?? '');
        } else {
            $sub = collectText($n['children'] ?? []);
            if ($sub !== '') {
                $parts[] = $sub;
            }
        }
    }
    return implode(' ', $parts);
}

/** @param array<int, array<string, mixed>> $nodes */
function findTagId(array $nodes, string $tag): ?int
{
    foreach ($nodes as $n) {
        if (($n['tag'] ?? '') === $tag) {
            return (int) $n['id'];
        }
        $found = findTagId($n['children'] ?? [], $tag);
        if ($found !== null) {
            return $found;
        }
    }
    return null;
}

$src = <<<'YUAI'
source Greeter {
  query greeting(name: String) : String
  command rename(next: String) : Result(String, String) invalidates [greeting]
}

component Main {
  signal greeting => Greeter.greeting(name: "PHP")
  signal rename = Greeter.rename

  render {
    <Column>
      {when greeting {
        Ready(msg) => <Text>{msg}</Text>
      }}
      <Button onClick={rename(next: "Elephpant")}>"Rename"</Button>
    </Column>
  }
}
YUAI;

$bundle = Yuai::compile($src);
assert($bundle !== '');

$prefix = 'Hello';
$greeter = (new Source())
    ->query('greeting', function (array $args) use (&$prefix): string {
        return "$prefix {$args['name']}";
    })
    ->command('rename', function (array $args) use (&$prefix): string {
        $prefix = "Hi {$args['next']}";
        return $prefix;
    });

$host = new Host($bundle, ['Greeter' => $greeter]);
$tree = $host->treeSnapshot();
$txt = collectText($tree['nodes']);
if (!str_contains($txt, 'Hello PHP')) {
    fwrite(STDERR, "Expected Hello PHP, got: $txt\n");
    exit(1);
}

$btnId = findTagId($tree['nodes'], 'Button');
if ($btnId === null) {
    fwrite(STDERR, "Button not found\n");
    exit(1);
}

$host->sendUserEvent($btnId, 'click');
$tree2 = $host->treeSnapshot();
$txt2 = collectText($tree2['nodes']);
if (!str_contains($txt2, 'Hi Elephpant PHP')) {
    fwrite(STDERR, "Expected Hi Elephpant PHP, got: $txt2\n");
    exit(1);
}

$snap = $host->snapshot();
$signed = Yuai::signSnapshot($snap, 'secret-key');
$verified = Yuai::verifySnapshot($signed, 'secret-key');
if ($verified !== $snap) {
    fwrite(STDERR, "Snapshot verification mismatch\n");
    exit(1);
}

$host->close();
echo "PASS: PHP source host + snapshot signing verified.\n";
