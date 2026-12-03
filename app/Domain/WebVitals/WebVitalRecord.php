<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\WebVitals;

final readonly class WebVitalRecord
{
    public function __construct(
        public string $url,
        public ?float $lcp,
        public ?float $inp,
        public ?float $cls,
        public ?string $periodFrom,
        public ?string $periodTo,
        public string $fetchedAt,
        public string $status = 'available',
        public string $formFactor = 'PHONE',
        public ?float $ttfb = null,
        public string $scope = 'url',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['url' => $this->url, 'form_factor' => $this->formFactor, 'lcp_ms' => $this->lcp, 'inp_ms' => $this->inp, 'cls' => $this->cls, 'ttfb_ms' => $this->ttfb, 'scope' => $this->scope,
            'period_from' => $this->periodFrom, 'period_to' => $this->periodTo, 'fetched_at' => $this->fetchedAt, 'status' => $this->status];
    }

    /** @return list<string> */
    public function needsWork(): array
    {
        $result = [];
        foreach (['LCP' => [$this->lcp, 2500], 'INP' => [$this->inp, 200], 'CLS' => [$this->cls, 0.1], 'TTFB' => [$this->ttfb, 800]] as $name => [$value, $good]) {
            if ($this->status === 'available' && $value !== null && $value > $good) {
                $result[] = $name;
            }
        }
        return $result;
    }

    /** @return list<string> */
    public function poorMetrics(): array
    {
        $result = [];
        foreach (['LCP' => [$this->lcp, 4000], 'INP' => [$this->inp, 500], 'CLS' => [$this->cls, 0.25], 'TTFB' => [$this->ttfb, 1800]] as $name => [$value, $poor]) {
            if ($this->status === 'available' && $value !== null && $value > $poor) {
                $result[] = $name;
            }
        }
        return $result;
    }

    public function severity(): string
    {
        if ($this->status !== 'available') {
            return 'no_data';
        }
        if ($this->poorMetrics() !== []) {
            return 'poor';
        }

        return $this->needsWork() !== [] ? 'needs_improvement' : 'good';
    }
}
