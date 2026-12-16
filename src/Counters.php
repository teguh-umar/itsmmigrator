<?php

namespace GlpiPlugin\Itsmmigrator;

/** Per-module counters of a run (spec §3 runs.counters, §10 summary table). */
final class Counters
{
    public const KEYS = ['fetched', 'matched', 'created', 'linked', 'updated', 'skipped', 'failed', 'orphan', 'needs_review'];

    /** @var array<string, array<string,int>> */
    private array $data = [];

    /** @var array<string, array<string,int>> finer counts that explain the main ones (how a user was matched); never user data */
    private array $details = [];

    public function add(string $module, string $key, int $n = 1): void
    {
        if (!in_array($key, self::KEYS, true)) {
            throw new \InvalidArgumentException("Unknown counter '$key'");
        }
        $this->data[$module][$key] = ($this->data[$module][$key] ?? 0) + $n;
    }

    public function detail(string $module, string $key, int $n = 1): void
    {
        $this->details[$module][$key] = ($this->details[$module][$key] ?? 0) + $n;
    }

    /** @return array<string, array<string,int>> */
    public function details(): array
    {
        return $this->details;
    }

    public function get(string $module, string $key): int
    {
        return $this->data[$module][$key] ?? 0;
    }

    /** @return array<string, array<string,int>> every module with every key, zeros included */
    public function all(): array
    {
        $out = [];
        foreach ($this->data as $module => $_) {
            foreach (self::KEYS as $k) {
                $out[$module][$k] = $this->data[$module][$k] ?? 0;
            }
        }
        return $out;
    }

    /**
     * Rebuild from a stored run's counters, so a web run can add to what earlier requests counted.
     *
     * @param array<string, array<string,int>> $data
     */
    public static function fromArray(array $data): self
    {
        $c = new self();
        foreach ($data as $module => $row) {
            foreach ((array) $row as $key => $n) {
                if (in_array($key, self::KEYS, true) && (int) $n > 0) {
                    $c->add((string) $module, (string) $key, (int) $n);
                }
            }
        }
        return $c;
    }

    /** Detail key prefix for the e-mail domains of unmatched people (rc43). */
    public const DOMAIN_DETAIL = 'no_match_domain:';

    /**
     * The detail lines of one module: the ordinary details on one line, the e-mail domains of unmatched
     * people (rc43) on their own line, most frequent first. Pure.
     *
     * @param array<string,int> $row
     * @return list<string>
     */
    public static function detailLines(string $module, array $row): array
    {
        $plain = $domains = [];
        foreach ($row as $k => $n) {
            if (str_starts_with((string) $k, self::DOMAIN_DETAIL)) {
                $domains[substr((string) $k, strlen(self::DOMAIN_DETAIL))] = (int) $n;
            } else {
                $plain[] = "$k $n";
            }
        }
        $out = [];
        if ($plain !== []) {
            $out[] = sprintf('%s detail: %s', $module, implode(', ', $plain));
        }
        if ($domains !== []) {
            uksort($domains, static fn ($a, $b): int => [$domains[$b], (string) $a] <=> [$domains[$a], (string) $b]);
            $out[] = sprintf('%s not matched, by e-mail domain: %s', $module, implode(', ', array_map(static fn ($d, $n): string => "$d $n", array_keys($domains), array_values($domains))));
        }
        return $out;
    }

    public function hasFailures(): bool
    {
        foreach ($this->data as $row) {
            if (($row['failed'] ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }
}
