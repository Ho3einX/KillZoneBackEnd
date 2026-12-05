<?php

declare(strict_types=1);

/**
 * Static introspection of controller methods for documentation:
 *  - validation rules passed to Validator::validate() (body = $r->all(), query = $r->query)
 *  - Persian message keys passed to Response::ok()/created()
 *  - whether the method paginates (Paginator::params)
 * Rule expressions are evaluated in the controller's class scope so class
 * constants and private static helpers resolve exactly as at runtime.
 */
final class ControllerIntrospector
{
    public static function inspect(string $class, string $method): array
    {
        $out = ['body' => [], 'query' => [], 'messages' => [], 'created' => false, 'paginated' => false, 'unresolved' => []];
        $rm = new ReflectionMethod($class, $method);
        $lines = file((string) $rm->getFileName());
        $src = implode('', array_slice($lines, $rm->getStartLine() - 1, $rm->getEndLine() - $rm->getStartLine() + 1));
        $body = substr($src, (int) strpos($src, '{') + 1);
        $body = substr($body, 0, (int) strrpos($body, '}'));

        preg_match_all("/Response::(ok|created)\(\s*'([a-z_]+\.[a-z_]+)'/", $body, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $out['messages'][] = $x[2];
            if ($x[1] === 'created') {
                $out['created'] = true;
            }
        }
        // message keys returned through ternaries / variables
        preg_match_all("/'([a-z_]+\.[a-z_]+)'/", $body, $m);
        $out['all_keys'] = array_values(array_unique($m[1]));
        $out['paginated'] = str_contains($body, 'Paginator::params');

        $offset = 0;
        while (($pos = strpos($body, 'Validator::validate(', $offset)) !== false) {
            $argsStart = $pos + strlen('Validator::validate(');
            [$args, $end] = self::splitArgs($body, $argsStart);
            $offset = $end;
            if (count($args) < 2) {
                continue;
            }
            $source = trim($args[0]);
            $target = str_contains($source, '$r->query') ? 'query' : 'body';
            // statements before this call (for local $rules variables)
            $stmtStart = strrpos(substr($body, 0, $pos), ";");
            $prelude = $stmtStart === false ? '' : substr($body, 0, $stmtStart + 1);
            $prelude = self::keepRuleStatements($prelude);
            $expr = trim($args[1]);
            $rules = self::evaluate($class, $prelude, $expr, $rm);
            if ($rules === null) {
                $out['unresolved'][] = $expr;
                continue;
            }
            $out[$target] = array_merge($out[$target], $rules);
        }
        return $out;
    }

    /** Keep only statements that build rule arrays (assignments to $rules / loops over them). */
    private static function keepRuleStatements(string $code): string
    {
        if (!str_contains($code, '$rules')) {
            return '';
        }
        $start = strpos($code, '$rules');
        return substr($code, $start);
    }

    private static function evaluate(string $class, string $prelude, string $expr, ReflectionMethod $rm): ?array
    {
        $file = (string) $rm->getFileName();
        $header = '';
        $src = (string) file_get_contents($file);
        if (preg_match('/^namespace\s+([^;]+);/m', $src, $ns)) {
            $header .= "namespace {$ns[1]};\n";
        }
        preg_match_all('/^use\s+[^;]+;/m', $src, $uses);
        $header .= implode("\n", $uses[0]) . "\n";
        $code = $header . $prelude . "\nreturn " . $expr . ";";
        $instance = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $fn = function () use ($code) {
            return eval($code);
        };
        try {
            $bound = Closure::bind($fn, $instance, $class);
            $res = $bound();
        } catch (Throwable) {
            return null;
        }
        return is_array($res) ? $res : null;
    }

    /** Split a call's top-level arguments starting right after "(". */
    private static function splitArgs(string $s, int $i): array
    {
        $depth = 0;
        $args = [];
        $cur = '';
        $len = strlen($s);
        $quote = null;
        for (; $i < $len; $i++) {
            $c = $s[$i];
            if ($quote !== null) {
                $cur .= $c;
                if ($c === '\\') {
                    $cur .= $s[++$i];
                    continue;
                }
                if ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                $cur .= $c;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                if ($depth === 0) {
                    $args[] = $cur;
                    return [$args, $i];
                }
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $args[] = $cur;
                $cur = '';
                continue;
            }
            $cur .= $c;
        }
        return [$args, $i];
    }

    public static function splitArgsPublic(string $s, int $i): array
    {
        return self::splitArgs($s, $i);
    }
}
