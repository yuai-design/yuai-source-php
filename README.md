# yuai-source-php

PHP 8.2+ source host SDK for [Yuai](https://github.com/yuai-design/yuai), using PHP's built-in `FFI` extension against `libyuai`.

## Usage

```php
use Yuai\Host;
use Yuai\Source;
use Yuai\Yuai;

$bundle = Yuai::compile(file_get_contents('app.yuai'));
$greeter = (new Source())
    ->query('greeting', fn(array $args) => "Hello {$args['name']}")
    ->command('rename', fn(array $args) => "Hi {$args['next']}");

$host = new Host($bundle, ['Greeter' => $greeter]);
$tree = $host->treeSnapshot();
$host->close();
```

## Testing

```bash
php -d ffi.enable=1 tests/SourceTest.php
```
