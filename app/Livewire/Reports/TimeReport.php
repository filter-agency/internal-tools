<?php

namespace App\Livewire\Reports;

use App\Domain\Reporting\TotalsDto;
use App\Enums\GroupBy;
use App\Livewire\Reports\Concerns\HasReportPeriod;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Layout('layouts.app')]
class TimeReport extends Component
{
    use HasReportPeriod;

    public string $groupBy = 'client';

    public function mount(): void
    {
        $this->mountHasReportPeriod();
    }

    /** Only the groupings this view has tabs for (time-report.blade.php); anything else falls back to Client. */
    public function updatedGroupBy(string $value): void
    {
        if (! in_array($value, ['client', 'project', 'task', 'user'], true)) {
            $this->groupBy = 'client';
        }
    }

    public function totals(): TotalsDto
    {
        return $this->buildQuery()->totals();
    }

    /** @return Collection<int, \stdClass> */
    public function rows(): Collection
    {
        return $this->buildQuery()->groupBy(GroupBy::tryFrom($this->groupBy) ?? GroupBy::Client);
    }

    #[Renderless]
    public function export(): StreamedResponse
    {
        return $this->exportCsv();
    }

    public function render(): View
    {
        $result = $this->buildQuery()->groupedReport(GroupBy::tryFrom($this->groupBy) ?? GroupBy::Client);

        return view('livewire.reports.time-report', [
            'totals' => $result->totals,
            'rows' => $result->rows,
        ]);
    }
}
