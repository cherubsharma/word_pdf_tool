<?php

namespace App\Services;

use RuntimeException;
use Throwable;

/**
 * Pure-PHP PDF page counter.
 *
 * Walks the real page tree (Catalog -> Pages -> Kids), honouring incremental
 * updates (latest definition wins) and compressed object streams. Returns null
 * whenever the count cannot be determined reliably (corrupt, encrypted,
 * unsupported constructs) so callers can fail closed.
 */
class PdfPageCounter
{
    private const MAX_BYTES = 67108864; // 64 MB
    private const MAX_DEPTH = 64;
    private const MAX_NODES = 100000;
    private const MAX_PARSE_DEPTH = 64;

    private string $s = '';
    private int $len = 0;

    public function count(string $bytes): ?int
    {
        try {
            return $this->doCount($bytes);
        } catch (Throwable) {
            return null;
        } finally {
            $this->s = '';
            $this->len = 0;
        }
    }

    private function doCount(string $bytes): ?int
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        if (strpos(substr($bytes, 0, 1024), '%PDF-') === false) {
            return null;
        }

        $this->s   = $bytes;
        $this->len = strlen($bytes);

        // ── 1. Scan indirect objects sequentially (skipping stream bodies) ──
        $objects   = [];   // num => ['pos' => int, 'val' => mixed]
        $objStms   = [];   // list of [pos, dict, start, length]
        $xrefDicts = [];   // list of [pos, dict]
        $ranges    = [];   // stream byte ranges [start, end]

        preg_match_all('/(?<![0-9])(\d{1,10})[ \t\r\n\f\0]+(\d{1,5})[ \t\r\n\f\0]+obj(?![A-Za-z0-9])/', $bytes, $m, PREG_OFFSET_CAPTURE);
        $skipUntil = 0;
        foreach ($m[0] as $i => [$full, $offset]) {
            if ($offset < $skipUntil) {
                continue;
            }
            $num = (int) $m[1][$i][0];
            $p   = $offset + strlen($full);
            try {
                $val = $this->parseValue($p, 0);
            } catch (Throwable) {
                continue;
            }
            $stream = null;
            if ($this->isDict($val)) {
                $q = $p;
                $this->skipWs($q);
                if (substr($this->s, $q, 6) === 'stream') {
                    $start = $q + 6;
                    if (substr($this->s, $start, 2) === "\r\n") {
                        $start += 2;
                    } elseif (($this->s[$start] ?? '') === "\n" || ($this->s[$start] ?? '') === "\r") {
                        $start += 1;
                    }
                    $declared = $val['__d']['Length'] ?? null;
                    $end      = null;
                    if (is_int($declared) && $declared >= 0 && $start + $declared <= $this->len) {
                        $r = $start + $declared;
                        $this->skipWs($r);
                        if (substr($this->s, $r, 9) === 'endstream') {
                            $end = $start + $declared;
                        }
                    }
                    if ($end === null) {
                        $e   = strpos($this->s, 'endstream', $start);
                        $end = $e === false ? $this->len : $e;
                    }
                    $stream    = [$start, $end - $start];
                    $skipUntil = $end;
                    $ranges[]  = [$start, $end];
                }
                $type = $this->name($val['__d']['Type'] ?? null);
                if ($type === 'ObjStm' && $stream !== null) {
                    $objStms[] = [$offset, $val, $stream[0], $stream[1]];
                } elseif ($type === 'XRef') {
                    $xrefDicts[] = [$offset, $val];
                }
            }
            $objects[$num] = ['pos' => $offset, 'val' => $val];
        }

        // ── 2. Objects stored inside object streams ──
        foreach ($objStms as [$pos, $dict, $start, $length]) {
            $d = $dict['__d'];
            $data = $this->decodeFlate(substr($this->s, $start, $length), $d);
            $n     = $d['N'] ?? null;
            $first = $d['First'] ?? null;
            if (! is_int($n) || ! is_int($first) || $n < 0 || $n > self::MAX_NODES) {
                return null;
            }
            if (! preg_match_all('/\G\s*(\d+)\s+(\d+)/', $data, $pairs, PREG_SET_ORDER) && $n > 0) {
                return null;
            }
            $saved = [$this->s, $this->len];
            $this->s   = $data;
            $this->len = strlen($data);
            try {
                $count = 0;
                foreach ($pairs as $pair) {
                    if ($count++ >= $n) {
                        break;
                    }
                    $objNum = (int) $pair[1];
                    $p      = $first + (int) $pair[2];
                    $val    = $this->parseValue($p, 0);
                    if (! isset($objects[$objNum]) || $objects[$objNum]['pos'] < $pos) {
                        $objects[$objNum] = ['pos' => $pos, 'val' => $val];
                    }
                }
            } finally {
                [$this->s, $this->len] = $saved;
            }
        }

        // ── 3. Trailer dictionaries ──
        $candidates = $xrefDicts;
        if (preg_match_all('/(?<![A-Za-z])trailer(?![A-Za-z])/', $bytes, $t, PREG_OFFSET_CAPTURE)) {
            foreach ($t[0] as [$word, $offset]) {
                if ($this->insideRange($offset, $ranges)) {
                    continue;
                }
                $p = $offset + 7;
                try {
                    $val = $this->parseValue($p, 0);
                } catch (Throwable) {
                    continue;
                }
                if ($this->isDict($val)) {
                    $candidates[] = [$offset, $val];
                }
            }
        }

        $root = null;
        $best = -1;
        foreach ($candidates as [$pos, $dict]) {
            if (array_key_exists('Encrypt', $dict['__d'])) {
                return null;
            }
            if (isset($dict['__d']['Root']) && $pos > $best) {
                $best = $pos;
                $root = $dict['__d']['Root'];
            }
        }
        if ($root === null) {
            return null;
        }

        // ── 4. Walk the page tree ──
        $catalog = $this->resolve($root, $objects);
        if (! $this->isDict($catalog) || ! isset($catalog['__d']['Pages'])) {
            return null;
        }
        $pagesRef = $catalog['__d']['Pages'];
        $pagesRoot = $this->resolve($pagesRef, $objects);
        if (! $this->isDict($pagesRoot)) {
            return null;
        }

        $leaves  = 0;
        $nodes   = 0;
        $visited = [];
        $stack   = [[$pagesRef, 1]];
        while ($stack) {
            [$ref, $depth] = array_pop($stack);
            if ($depth > self::MAX_DEPTH || ++$nodes > self::MAX_NODES) {
                return null;
            }
            if (! $this->isRef($ref)) {
                return null;
            }
            $id = $ref['__r'];
            if (isset($visited[$id])) {
                return null; // cycle or shared node
            }
            $visited[$id] = true;
            $node = $this->resolve($ref, $objects);
            if (! $this->isDict($node)) {
                return null;
            }
            $kids = $node['__d']['Kids'] ?? null;
            if ($kids === null) {
                $leaves++;
                continue;
            }
            if (! is_array($kids) || ! isset($kids['__a'])) {
                return null;
            }
            foreach ($kids['__a'] as $kid) {
                $stack[] = [$kid, $depth + 1];
            }
        }

        $declared = $pagesRoot['__d']['Count'] ?? null;
        $pages    = is_int($declared) ? max($leaves, $declared) : $leaves;

        return $pages > 0 ? $pages : null;
    }

    private function insideRange(int $offset, array $ranges): bool
    {
        foreach ($ranges as [$a, $b]) {
            if ($offset >= $a && $offset < $b) {
                return true;
            }
        }

        return false;
    }

    private function decodeFlate(string $raw, array $dict): string
    {
        $filter = $dict['Filter'] ?? null;
        if (is_array($filter) && isset($filter['__a'])) {
            if (count($filter['__a']) !== 1) {
                throw new RuntimeException('unsupported filter chain');
            }
            $filter = $filter['__a'][0];
        }
        if ($this->name($filter) !== 'FlateDecode') {
            throw new RuntimeException('unsupported filter');
        }
        if (isset($dict['DecodeParms'])) {
            throw new RuntimeException('predictors unsupported');
        }
        $out = @zlib_decode($raw);
        if ($out === false) {
            throw new RuntimeException('inflate failed');
        }

        return $out;
    }

    private function resolve(mixed $v, array $objects): mixed
    {
        $guard = 0;
        while ($this->isRef($v)) {
            if (++$guard > 32 || ! isset($objects[$v['__r']])) {
                return null;
            }
            $v = $objects[$v['__r']]['val'];
        }

        return $v;
    }

    private function isDict(mixed $v): bool
    {
        return is_array($v) && isset($v['__d']);
    }

    private function isRef(mixed $v): bool
    {
        return is_array($v) && isset($v['__r']);
    }

    private function name(mixed $v): ?string
    {
        return is_array($v) && isset($v['__n']) ? $v['__n'] : null;
    }

    // ── Tokenizer / recursive-descent value parser ──────────────────────

    private function skipWs(int &$p): void
    {
        while ($p < $this->len) {
            $c = $this->s[$p];
            if ($c === ' ' || $c === "\n" || $c === "\r" || $c === "\t" || $c === "\f" || $c === "\0") {
                $p++;
            } elseif ($c === '%') {
                while ($p < $this->len && $this->s[$p] !== "\n" && $this->s[$p] !== "\r") {
                    $p++;
                }
            } else {
                break;
            }
        }
    }

    private function parseValue(int &$p, int $depth): mixed
    {
        if ($depth > self::MAX_PARSE_DEPTH) {
            throw new RuntimeException('too deep');
        }
        $this->skipWs($p);
        if ($p >= $this->len) {
            throw new RuntimeException('eof');
        }
        $c = $this->s[$p];

        if ($c === '<' && ($this->s[$p + 1] ?? '') === '<') {
            $p += 2;
            $dict = [];
            while (true) {
                $this->skipWs($p);
                if ($p >= $this->len) {
                    throw new RuntimeException('eof in dict');
                }
                if ($this->s[$p] === '>' && ($this->s[$p + 1] ?? '') === '>') {
                    $p += 2;
                    break;
                }
                $key = $this->parseValue($p, $depth + 1);
                if (! is_array($key) || ! isset($key['__n'])) {
                    throw new RuntimeException('bad key');
                }
                $dict[$key['__n']] = $this->parseValue($p, $depth + 1);
            }

            return ['__d' => $dict];
        }
        if ($c === '<') {
            $e = strpos($this->s, '>', $p);
            if ($e === false) {
                throw new RuntimeException('eof in hex');
            }
            $p = $e + 1;

            return ['__s' => ''];
        }
        if ($c === '[') {
            $p++;
            $arr = [];
            while (true) {
                $this->skipWs($p);
                if ($p >= $this->len) {
                    throw new RuntimeException('eof in array');
                }
                if ($this->s[$p] === ']') {
                    $p++;
                    break;
                }
                $arr[] = $this->parseValue($p, $depth + 1);
            }

            return ['__a' => $arr];
        }
        if ($c === '(') {
            $level = 0;
            while ($p < $this->len) {
                $ch = $this->s[$p];
                if ($ch === '\\') {
                    $p += 2;
                    continue;
                }
                if ($ch === '(') {
                    $level++;
                } elseif ($ch === ')') {
                    $level--;
                    if ($level === 0) {
                        $p++;

                        return ['__s' => ''];
                    }
                }
                $p++;
            }
            throw new RuntimeException('eof in string');
        }
        if ($c === '/') {
            $p++;
            $start = $p;
            while ($p < $this->len && ! $this->isDelimiter($this->s[$p])) {
                $p++;
            }
            $raw = substr($this->s, $start, $p - $start);
            $raw = preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn ($mm) => chr((int) hexdec($mm[1])), $raw);

            return ['__n' => $raw];
        }
        if ($c === ']' || $c === '>' || $c === ')' || $c === '{' || $c === '}') {
            throw new RuntimeException('unexpected delimiter');
        }

        $start = $p;
        while ($p < $this->len && ! $this->isDelimiter($this->s[$p])) {
            $p++;
        }
        $tok = substr($this->s, $start, $p - $start);
        if ($tok === '') {
            throw new RuntimeException('empty token');
        }
        if (ctype_digit($tok)) {
            if (preg_match('/\G[ \t\r\n\f\0]+(\d+)[ \t\r\n\f\0]+R(?![A-Za-z0-9])/', $this->s, $r, 0, $p)) {
                $p += strlen($r[0]);

                return ['__r' => (int) $tok];
            }

            return (int) $tok;
        }
        if (preg_match('/^[+-]?\d+$/', $tok)) {
            return (int) $tok;
        }
        if (is_numeric($tok)) {
            return (float) $tok;
        }
        if ($tok === 'true' || $tok === 'false') {
            return $tok === 'true';
        }
        if ($tok === 'null') {
            return null;
        }

        return ['__k' => $tok];
    }

    private function isDelimiter(string $c): bool
    {
        return $c === ' ' || $c === "\n" || $c === "\r" || $c === "\t" || $c === "\f" || $c === "\0"
            || $c === '(' || $c === ')' || $c === '<' || $c === '>' || $c === '[' || $c === ']'
            || $c === '{' || $c === '}' || $c === '/' || $c === '%';
    }
}
