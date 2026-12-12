--TEST--
native interception advises a generator method once, at the call, never on resume
--SKIPIF--
<?php if (!extension_loaded("winter_boot")) die("skip winter_boot not loaded"); ?>
--FILE--
<?php
namespace dev\winterframework\core\aop {
    class NativeAopDriver {
        public static $skip = null;
        public static function begin($target, string $class, string $method, array $args): array {
            echo "  begin:$method:", json_encode($args), "\n";
            if (self::$skip !== null) {
                return ['proceed' => false, 'value' => self::$skip];
            }
            return ['proceed' => true, 'value' => null, 'exCtx' => new \stdClass(), 'interceptor' => new \stdClass()];
        }
        public static function finish($exCtx, $interceptor, string $outcome, $payload) {
            echo "  finish:$outcome:", is_object($payload) ? get_class($payload) : var_export($payload, true), "\n";
            return null;
        }
    }
}
namespace {
    use dev\winterframework\core\aop\NativeAopDriver;

    class GenSvc {
        public function numbers(int $n): \Generator {
            echo "  body start\n";
            for ($i = 1; $i <= $n; $i++) {
                $got = yield $i;
                if ($got !== null) {
                    echo "  got $got\n";
                }
            }
            return 'done';
        }
        public function failing(): \Generator {
            yield 1;
            throw new \RuntimeException('gen-boom');
        }
        public function outer(): \Generator {
            yield 0;
            yield from $this->numbers(2);
        }
    }
    foreach (['numbers', 'failing', 'outer'] as $m) {
        winter_boot_advise(GenSvc::class, $m);
    }
    $s = new GenSvc();

    echo "call:\n";
    $g = $s->numbers(3);
    echo "iterate:\n";
    foreach ($g as $v) {
        echo "  v=$v\n";
    }
    echo "  return=", $g->getReturn(), "\n";

    echo "send:\n";
    $g = $s->numbers(2);
    $g->current();
    $g->send('x');
    $g->next();

    echo "throw inside the generator:\n";
    $g = $s->failing();
    try {
        foreach ($g as $v) {
            echo "  v=$v\n";
        }
    } catch (RuntimeException $e) {
        echo "  caught ", $e->getMessage(), "\n";
    }

    echo "throw into the generator:\n";
    $g = $s->numbers(3);
    $g->current();
    try {
        $g->throw(new LogicException('injected'));
    } catch (LogicException $e) {
        echo "  caught ", $e->getMessage(), "\n";
    }

    echo "yield from an advised generator:\n";
    foreach ($s->outer() as $v) {
        echo "  v=$v\n";
    }

    echo "skip returns the aspect's generator:\n";
    NativeAopDriver::$skip = (function () { yield 'cached'; })();
    foreach ($s->numbers(5) as $v) {
        echo "  v=$v\n";
    }
    NativeAopDriver::$skip = null;
}
?>
--EXPECT--
call:
  begin:numbers:[3]
  finish:returned:Generator
iterate:
  body start
  v=1
  v=2
  v=3
  return=done
send:
  begin:numbers:[2]
  finish:returned:Generator
  body start
  got x
throw inside the generator:
  begin:failing:[]
  finish:returned:Generator
  v=1
  caught gen-boom
throw into the generator:
  begin:numbers:[3]
  finish:returned:Generator
  body start
  caught injected
yield from an advised generator:
  begin:outer:[]
  finish:returned:Generator
  v=0
  begin:numbers:[2]
  finish:returned:Generator
  body start
  v=1
  v=2
skip returns the aspect's generator:
  begin:numbers:[5]
  v=cached
