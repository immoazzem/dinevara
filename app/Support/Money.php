<?php

namespace App\Support;

/**
 * Integer minor-unit money (BDT paisa). Floats are banned in money paths:
 * percentages use integer basis points with half-up rounding at defined
 * points only (spec section 9).
 */
final class Money
{
    private function __construct(public readonly int $minor) {}

    public static function of(int $minor): self
    {
        return new self($minor);
    }

    public static function taka(int $taka): self
    {
        return new self($taka * 100);
    }

    public function add(self $other): self
    {
        return new self($this->minor + $other->minor);
    }

    public function subtract(self $other): self
    {
        return new self($this->minor - $other->minor);
    }

    public function times(int $qty): self
    {
        return new self($this->minor * $qty);
    }

    /** Percentage in basis points (500 = 5%), rounded half-up. */
    public function percentage(int $basisPoints): self
    {
        return new self(self::roundHalfUp($this->minor * $basisPoints, 10000));
    }

    /** Extract the VAT portion of a VAT-inclusive amount. */
    public function extractVat(int $basisPoints): self
    {
        if ($basisPoints === 0) {
            return new self(0);
        }

        return new self(self::roundHalfUp($this->minor * $basisPoints, 10000 + $basisPoints));
    }

    /**
     * Split into $parts shares; remainder paisa go deterministically to
     * the first shares (+1 each) so shares always sum to the total.
     *
     * @return array<int, self>
     */
    public function splitEvenly(int $parts): array
    {
        $base = intdiv($this->minor, $parts);
        $remainder = $this->minor - $base * $parts;
        $shares = [];
        for ($i = 0; $i < $parts; $i++) {
            $shares[] = new self($base + ($i < $remainder ? 1 : 0));
        }

        return $shares;
    }

    /**
     * Largest-remainder allocation of this amount across weights, so the
     * allocated parts sum to the total exactly (used for line discounts).
     *
     * @param  array<int, int>  $weights
     * @return array<int, self>
     */
    public function allocate(array $weights): array
    {
        $totalWeight = array_sum($weights);
        if ($totalWeight === 0) {
            return array_map(fn () => new self(0), $weights);
        }

        $parts = [];
        $remainders = [];
        $allocated = 0;
        foreach ($weights as $i => $weight) {
            $exact = $this->minor * $weight;
            $parts[$i] = intdiv($exact, $totalWeight);
            $remainders[$i] = $exact % $totalWeight;
            $allocated += $parts[$i];
        }

        $leftover = $this->minor - $allocated;
        $order = array_keys($remainders);
        usort($order, fn ($a, $b) => $remainders[$b] <=> $remainders[$a]);
        for ($i = 0; $i < $leftover; $i++) {
            $parts[$order[$i % count($order)]]++;
        }

        return array_map(fn (int $v) => new self($v), $parts);
    }

    public function format(): string
    {
        $sign = $this->minor < 0 ? '-' : '';
        $abs = abs($this->minor);

        return $sign.'৳'.number_format(intdiv($abs, 100)).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function roundHalfUp(int $numerator, int $denominator): int
    {
        $sign = $numerator < 0 ? -1 : 1;
        $abs = abs($numerator);

        return $sign * intdiv($abs * 2 + $denominator, $denominator * 2);
    }
}
