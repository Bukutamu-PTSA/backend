<?php

namespace App\Services;

use App\Models\CompanySize;
use App\Models\Complaint;
use App\Models\ComplaintCategory;
use App\Models\Notification;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportService
{
    public function getTotalComplaints(): int
    {
        return Complaint::count();
    }

    public function getComplaintsByStatus(): array
    {
        return Complaint::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();
    }

    public function getComplaintsByCategory(): array
    {
        return ComplaintCategory::query()
            ->withCount('complaints')
            ->orderBy('id')
            ->get()
            ->pluck('complaints_count', 'category_name')
            ->toArray();
    }

    public function getComplaintsByCompanySize(): array
    {
        return CompanySize::query()
            ->leftJoin('companies', function ($join) {
                $join->on(
                    'companies.jumlah_naker',
                    '>=',
                    'company_sizes.min_employees'
                )
                    ->where(function ($query) {
                        $query->whereNull('company_sizes.max_employees')
                            ->orWhereColumn(
                                'companies.jumlah_naker',
                                '<=',
                                'company_sizes.max_employees'
                            );
                    });
            })
            ->leftJoin(
                'complaints',
                'complaints.company_id',
                '=',
                'companies.id'
            )
            ->select(
                'company_sizes.size_name',
                DB::raw('COUNT(complaints.id) as total')
            )
            ->groupBy(
                'company_sizes.id',
                'company_sizes.size_name'
            )
            ->orderBy('company_sizes.id')
            ->pluck('total', 'size_name')
            ->toArray();
    }

    public function getRecentComplaints(int $limit = 5)
    {
        return Complaint::query()
            ->with([
                'complainant',
                'company',
                'category',
            ])
            ->latest('complaint_date')
            ->limit($limit)
            ->get();
    }

    public function getComplaintNotifications(int $limit = 10): array
    {
        $unreadQuery = Complaint::query()
            ->whereDoesntHave('notifications', fn ($query) => $query
                ->whereNull('user_id')
                ->where('is_read', true));

        $unread = (clone $unreadQuery)->count();

        $complaints = $unreadQuery
            ->with([
                'complainant:id,nama_lengkap',
                'company:id,nama_perusahaan',
                'category:id,category_name',
            ])
            ->latest('complaints.complaint_date')
            ->limit($limit)
            ->get();

        return [
            'count' => $unread,
            'notifications' => $complaints->map(fn (Complaint $complaint) => [
                'complaint_id' => $complaint->id,
                'ticket_number' => $complaint->ticket_number,
                'category' => $complaint->category?->category_name,
                'complainant_name' => $complaint->complainant?->nama_lengkap,
                'company' => $complaint->company?->nama_perusahaan,
                'is_read' => false,
                'created_at' => $complaint->created_at?->toIso8601String(),
            ])->values(),
        ];
    }

    public function markComplaintNotificationRead(Complaint $complaint): void
    {
        Notification::updateOrCreate(
            ['complaint_id' => $complaint->id, 'user_id' => null],
            [
                'title' => 'Aduan '.$complaint->ticket_number,
                'content' => $complaint->category?->category_name ?? $complaint->description,
                'is_read' => true,
            ]
        );
    }

    public function getComplaintsByCategoryWithDateRange(
        ?string $startDate,
        ?string $endDate
    ) {
        $query = Complaint::query();

        if ($startDate && $endDate) {
            $query->whereBetween('complaint_date', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ]);
        }

        return $query
            ->select(
                'category_id',
                DB::raw('COUNT(*) as total')
            )
            ->with('category:id,category_name')
            ->groupBy('category_id')
            ->get();
    }

    public function getComplaintsByCompanySizeWithDateRange(
        ?string $startDate,
        ?string $endDate
    ) {
        $query = CompanySize::query()
            ->leftJoin('companies', function ($join) {
                $join->on(
                    'companies.jumlah_naker',
                    '>=',
                    'company_sizes.min_employees'
                )
                    ->where(function ($query) {
                        $query->whereNull('company_sizes.max_employees')
                            ->orWhereColumn(
                                'companies.jumlah_naker',
                                '<=',
                                'company_sizes.max_employees'
                            );
                    });
            })
            ->leftJoin('complaints', function ($join) use ($startDate, $endDate) {
                $join->on(
                    'complaints.company_id',
                    '=',
                    'companies.id'
                );

                if ($startDate && $endDate) {
                    $join->whereBetween('complaints.complaint_date', [
                        Carbon::parse($startDate)->startOfDay(),
                        Carbon::parse($endDate)->endOfDay(),
                    ]);
                }
            });

        return $query
            ->select(
                'company_sizes.size_name',
                DB::raw('COUNT(complaints.id) as total')
            )
            ->groupBy(
                'company_sizes.id',
                'company_sizes.size_name'
            )
            ->orderBy('company_sizes.id')
            ->pluck('total', 'size_name')
            ->toArray();
    }

    public function exportComplaintsCsv(array $filters): StreamedResponse
    {
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="laporan-pengaduan-'.now()->format('Ymd_His').'.csv"; filename*=UTF-8\'\'laporan-pengaduan-'.now()->format('Ymd_His').'.csv',
        ];

        return response()->stream(function () use ($filters) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                'Nomor Tiket',
                'Deskripsi',
                'Status',
                'Prioritas',
                'Pelapor',
                'Perusahaan',
                'Kategori',
                'Tanggal',
            ]);

            $query = Complaint::query()
                ->with([
                    'complainant',
                    'company',
                    'category',
                ]);

            if (! empty($filters['status'])) {
                $query->where('status', $filters['status']);
            }

            if (! empty($filters['start_date']) && ! empty($filters['end_date'])) {
                $query->whereBetween('complaint_date', [
                    Carbon::parse($filters['start_date'])->startOfDay(),
                    Carbon::parse($filters['end_date'])->endOfDay(),
                ]);
            }

            $query->chunk(200, function ($complaints) use ($handle) {
                foreach ($complaints as $complaint) {
                    fputcsv($handle, [
                        $complaint->ticket_number,
                        $complaint->description,
                        $complaint->status,
                        $complaint->priority,
                        $complaint->complainant->nama_lengkap ?? '-',
                        $complaint->company->nama_perusahaan ?? '-',
                        $complaint->category->category_name ?? '-',
                        $complaint->complaint_date?->format('Y-m-d H:i'),
                    ]);
                }
            });

            fclose($handle);
        }, 200, $headers);
    }

    public function exportComplaintsPdf(array $filters): StreamedResponse
    {
        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="laporan-pengaduan-'.now()->format('Ymd_His').'.pdf"; filename*=UTF-8\'\'laporan-pengaduan-'.now()->format('Ymd_His').'.pdf',
        ];

        return response()->stream(function () use ($filters) {
            $data = $this->getReportData($filters);

            $options = new Options;
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');

            $dompdf = new Dompdf($options);
            $dompdf->loadHtml($this->buildPdfHtml($data), 'UTF-8');
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();

            echo $dompdf->output();
        }, 200, $headers);
    }

    /**
     * Ekspor pengaduan ke .xlsx untuk satu periode: harian, bulanan, triwulan, atau tahunan.
     *
     * @param  array{period: string, date?: ?string, year?: ?int, month?: ?int, quarter?: ?int}  $filters
     */
    public function exportComplaintsExcel(array $filters): BinaryFileResponse|JsonResponse
    {
        ['start' => $start, 'end' => $end, 'label' => $periodLabel, 'suffix' => $fileSuffix]
            = $this->resolveExportPeriod($filters);

        $query = Complaint::query()
            ->with(['complainant', 'company.sector', 'company.size', 'category'])
            ->where('complaint_date', '>=', $start)
            ->where('complaint_date', '<', $end)
            ->orderBy('complaint_date')
            ->orderBy('id');

        $total = (clone $query)->count();

        if ($total === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada data pengaduan pada periode '.$periodLabel.'.',
            ], 404);
        }

        $rows = $query->lazy(200)->values()->map(fn (Complaint $complaint, int $index) => [
            $index + 1,
            $complaint->ticket_number ?? '-',
            $complaint->complaint_date?->copy()->locale('id')->translatedFormat('d M Y') ?? '-',
            $complaint->jenis_pengaduan_label ?? '-',
            $complaint->complainant?->nama_lengkap ?? '-',
            $complaint->complainant?->jabatan ?? '-',
            $complaint->complainant?->no_telp ?? '-',
            $complaint->complainant?->email ?? '-',
            $complaint->company?->nama_perusahaan ?? '-',
            $complaint->company?->sector?->sector_name ?? '-',
            (int) ($complaint->company?->jumlah_naker ?? 0),
            $complaint->company?->size?->size_name ?? '-',
            $complaint->company?->provinsi ?? '-',
            $complaint->company?->kota_kab ?? '-',
            $complaint->description ?? '-',
        ]);

        $path = tempnam(sys_get_temp_dir(), 'report-pengaduan');

        app(XlsxWriter::class)->write($path, [
            'No',
            'No. Tiket',
            'Tanggal Pengaduan',
            'Jenis Pengaduan',
            'Pelapor',
            'Jabatan',
            'No. Telp Pelapor',
            'Email Pelapor',
            'Perusahaan',
            'Sektor Industri',
            'Jumlah Tenaga Kerja',
            'Skala Usaha',
            'Provinsi',
            'Kota/Kabupaten',
            'Deskripsi Aduan',
        ], $rows, [
            'title' => 'Report Pengaduan',
            'subtitle' => 'Periode: '.$periodLabel.' ('.number_format($total, 0, ',', '.').' data)',
            'sheet_name' => 'Report Pengaduan',
            'column_widths' => [6, 22, 18, 28, 24, 18, 18, 28, 30, 28, 12, 14, 22, 24, 60],
        ]);

        return response()
            ->download($path, 'Report_Pengaduan_'.$fileSuffix.'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend();
    }

    /**
     * Rentang [start, end) beserta label dan suffix nama file untuk periode ekspor.
     *
     * @param  array{period: string, date?: ?string, year?: ?int, month?: ?int, quarter?: ?int}  $filters
     * @return array{start: Carbon, end: Carbon, label: string, suffix: string}
     */
    private function resolveExportPeriod(array $filters): array
    {
        $period = $filters['period'];
        $year = (int) ($filters['year'] ?? 0);
        $quarter = (int) ($filters['quarter'] ?? 1);

        $start = match ($period) {
            'daily' => Carbon::createFromFormat('Y-m-d', $filters['date'])->startOfDay(),
            'monthly' => Carbon::create($year, (int) $filters['month'], 1),
            'quarterly' => Carbon::create($year, ($quarter - 1) * 3 + 1, 1),
            'yearly' => Carbon::create($year, 1, 1),
        };

        $end = match ($period) {
            'daily' => $start->copy()->addDay(),
            'monthly' => $start->copy()->addMonthNoOverflow(),
            'quarterly' => $start->copy()->addMonthsNoOverflow(3),
            'yearly' => $start->copy()->addYearNoOverflow(),
        };

        $localized = fn (Carbon $date, string $format) => $date->copy()->locale('id')->translatedFormat($format);

        [$label, $suffix] = match ($period) {
            'daily' => [$localized($start, 'd F Y'), $start->format('Y-m-d')],
            'monthly' => [$localized($start, 'F Y'), $start->format('Y-m')],
            'quarterly' => [
                'Triwulan '.['I', 'II', 'III', 'IV'][$quarter - 1]." {$year} ("
                    .$localized($start, 'F').' – '.$localized($end->copy()->subMonthNoOverflow(), 'F').')',
                "{$year}-TW{$quarter}",
            ],
            'yearly' => ["Tahun {$year}", (string) $year],
        };

        return compact('start', 'end', 'label', 'suffix');
    }

    private function getReportData(array $filters): array
    {
        $totals = $this->getComplaintsByCategoryWithDateRange(
            $filters['start_date'] ?? null,
            $filters['end_date'] ?? null
        )->pluck('total', 'category.category_name');

        $byCategory = ComplaintCategory::query()
            ->orderBy('id')
            ->pluck('category_name')
            ->mapWithKeys(fn ($name) => [$name => (int) $totals->get($name, 0)])
            ->all();

        $byCompanySize = $this->getComplaintsByCompanySizeWithDateRange(
            $filters['start_date'] ?? null,
            $filters['end_date'] ?? null
        );

        return compact('byCategory', 'byCompanySize', 'filters');
    }

    private function buildPdfHtml(array $data): string
    {
        $period = 'Semua Waktu';
        if (! empty($data['filters']['start_date']) && ! empty($data['filters']['end_date'])) {
            $period = Carbon::parse($data['filters']['start_date'])->format('d M Y')
                .' s.d. '
                .Carbon::parse($data['filters']['end_date'])->format('d M Y');
        }

        $printedAt = now()->format('d M Y H:i');

        $categoryChart = $this->renderBarChart('Grafik Jumlah Pengaduan per Kategori', $data['byCategory']);
        $sizeChart = $this->renderBarChart('Grafik Jumlah Pengaduan per Ukuran Perusahaan', $data['byCompanySize']);

        return <<<HTML
<!doctype html>
<html><head><meta charset="UTF-8"><style>
body { font-family: DejaVu Sans, sans-serif; font-size: 10.5pt; color: #1f2d3d; line-height: 1.45; }
h1 { font-size: 16pt; margin: 0 0 3px; text-align: center; color: #2b3a55; }
.meta { text-align: center; font-size: 9pt; color: #6b7c8c; }
.rule { border-bottom: 2px solid #2b3a55; margin: 10px 0 16px; }

.chart-card { border:1px solid #dde3e9; border-radius:8px; padding:14px 16px; margin-bottom:16px; page-break-inside:avoid; }
.chart-head { width:100%; border-collapse:collapse; margin-bottom:12px; }
.chart-head td { border-bottom:1px solid #eef1f4; padding-bottom:7px; }
.chart-title { font-size:11pt; font-weight:bold; color:#2b3a55; }
.chart-sub { font-size:8pt; color:#8a9aa8; text-align:right; }

.bars-table { width:100%; border-collapse:collapse; }
.bar-label { width:34%; font-size:9pt; color:#33475b; padding:4px 10px 4px 0; }
.bar-track { height:18px; background-color:#f4f7f9; vertical-align:middle; }
.bar { height:10px; background:#4a6d8c; border-radius:2px; }
.bar-value { width:45px; font-size:9pt; color:#5b6b7b; text-align:right; }
.bar-total td { border-top:1px solid #eef1f4; padding-top:6px; font-size:9pt; font-weight:bold; color:#2b3a55; }
.chart-empty { margin:0; font-size:9pt; color:#8a9aa8; }

@page { margin: 18mm 20mm; }
</style></head><body>

<h1>Laporan Rekap Pengaduan</h1>
<div class="meta">Periode: {$period} &nbsp;|&nbsp; Dicetak: {$printedAt}</div>
<div class="rule"></div>

{$categoryChart}

{$sizeChart}

</body></html>
HTML;
    }

    private function renderBarChart(string $title, array $values): string
    {
        $escapedTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');

        if (empty($values)) {
            return '<div class="chart-card">
            <table class="chart-head"><tr>
                <td class="chart-title">'.$escapedTitle.'</td>
                <td class="chart-sub">Tidak ada data</td>
            </tr></table>
            <p class="chart-empty">Belum ada kategori terdaftar.</p>
        </div>';
        }

        $axisMax = $this->niceAxisMax(max(1, (int) max($values)));

        $rowsHtml = '';
        $total = 0;
        foreach ($values as $label => $count) {
            $count = (int) $count;
            $total += $count;
            $barWidth = $count > 0 ? max((int) round(($count / $axisMax) * 100), 1) : 0;
            $escapedLabel = htmlspecialchars((string) $label, ENT_QUOTES, 'UTF-8');

            $rowsHtml .= '<tr>
            <td class="bar-label">'.$escapedLabel.'</td>
            <td class="bar-track"><div class="bar" style="width:'.$barWidth.'%;"></div></td>
            <td class="bar-value">'.$count.'</td>
        </tr>';
        }

        $rowsHtml .= '<tr class="bar-total">
            <td class="bar-label">Total</td>
            <td class="bar-track"></td>
            <td class="bar-value">'.$total.'</td>
        </tr>';

        return <<<HTML
    <div class="chart-card">
        <table class="chart-head"><tr>
            <td class="chart-title">{$escapedTitle}</td>
            <td class="chart-sub">Skala 0 - {$axisMax}</td>
        </tr></table>
        <table class="bars-table">
            {$rowsHtml}
        </table>
    </div>
    HTML;
    }

    private function niceAxisMax(int $max): int
    {
        if ($max <= 10) {
            return 10;
        }

        $magnitude = (int) pow(10, floor(log10($max)));
        $residual = $max / $magnitude;

        $niceResidual = match (true) {
            $residual <= 1 => 1,
            $residual <= 2 => 2,
            $residual <= 5 => 5,
            default => 10,
        };

        return $niceResidual * $magnitude;
    }
}
