<?php

namespace App\Application\Proposals;

use App\Models\Proposal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Proposal numbers (root docs/32 §2): `<prefix>-<year>-<0001>`, from a
 * per-tenant counter per year read under a row lock, so two proposals made
 * at the same moment never share one. A new version keeps its number.
 */
class ProposalNumbers
{
    public function __construct(private ProposalSettings $settings) {}

    public function next(): string
    {
        $year = Proposal::today()->year;
        $n = DB::transaction(fn () => $this->increment($year));

        return sprintf('%s-%d-%04d', $this->settings->numberPrefix(), $year, $n);
    }

    private function increment(int $year): int
    {
        $row = DB::table('proposal_sequences')->where('year', $year)->lockForUpdate()->first();

        if ($row === null) {
            try {
                DB::table('proposal_sequences')->insert(['year' => $year, 'last' => 0]);
            } catch (QueryException) {
                // Someone else made this year's row a moment ago: use theirs.
            }

            $row = DB::table('proposal_sequences')->where('year', $year)->lockForUpdate()->first();
        }

        $next = (int) $row->last + 1;
        DB::table('proposal_sequences')->where('year', $year)->update(['last' => $next]);

        return $next;
    }
}
