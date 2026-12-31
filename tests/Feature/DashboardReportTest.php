<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanySize;
use App\Models\Complainant;
use App\Models\Complaint;
use App\Models\ComplaintCategory;
use App\Models\User;
use App\Services\ReportService;
use Database\Seeders\CompanySizeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use ReflectionMethod;
use Tests\TestCase;
use ZipArchive;

class DashboardReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CompanySizeSeeder::class);
    }

    private function createAdmin(): User
    {
        return User::create([
            'username' => 'report_admin',
            'email' => 'report_admin@mail.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
    }

    private function createComplaint(
        string $status = 'DIPROSES',
        int $jumlahNaker = 25,
        ?string $complaintDate = null
    ): Complaint {
        $category = ComplaintCategory::firstOrCreate(
            ['category_code' => 'UPAH_KERJA'],
            ['category_name' => 'Upah Kerja']
        );

        $complainant = Complainant::create([
            'nama_lengkap' => 'Budi Santoso',
            'nik' => fake()->unique()->numerify('################'),
            'alamat' => 'Jl. Test No. 1',
            'jenis_kelamin' => 'laki-laki',
            'jabatan' => 'Pekerja',
            'no_telp' => '081234567890',
            'email' => fake()->unique()->safeEmail(),
        ]);

        $company = Company::create([
            'nama_perusahaan' => 'PT Test '.fake()->unique()->numberBetween(1, 99999),
            'sector_id' => 1,
            'size_id' => CompanySize::where('min_employees', '<=', $jumlahNaker)
                ->where(fn ($query) => $query->whereNull('max_employees')->orWhere('max_employees', '>=', $jumlahNaker))
                ->value('id'),
            'alamat' => 'Jl. Test No. 2',
            'jumlah_naker' => $jumlahNaker,
            'provinsi' => 'Jawa Barat',
            'kota_kab' => 'Bekasi',
            'kecamatan' => 'Cikarang',
            'kelurahan' => 'Waluya',
            'no_telp' => '0211234567',
            'email' => fake()->unique()->companyEmail(),
        ]);

        return Complaint::create([
            'complainant_id' => $complainant->id,
            'company_id' => $company->id,
            'category_id' => $category->id,
            'ticket_number' => 'TCK-TEST-'.fake()->unique()->numerify('######'),
            'description' => 'Pengaduan untuk pengujian dashboard report.',
            'status' => $status,
            'priority' => 'MEDIUM',
            'complaint_date' => $complaintDate ?? '2026-09-02 10:00:00',
        ]);
    }

    public function test_admin_can_view_dashboard_overview(): void
    {
        $admin = $this->createAdmin();

        $this->createComplaint('DIPROSES', 25);
        $this->createComplaint('DIPROSES', 10);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/dashboard/overview');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total_complaints', 2)
            ->assertJsonPath('data.complaints_by_status.DIPROSES', 2)
            ->assertJsonPath('data.complaints_by_company_size.Menengah', 1)
            ->assertJsonPath('data.complaints_by_company_size.Kecil', 1);

        $this->assertCount(2, $response->json('data.recent_complaints'));
    }

    public function test_non_admin_cannot_view_dashboard_overview(): void
    {
        $user = User::create([
            'username' => 'regular_user',
            'email' => 'regular@mail.com',
            'password' => bcrypt('password'),
            'role' => 'pelapor',
        ]);

        $this->actingAs($user)
            ->getJson('/api/v1/dashboard/overview')
            ->assertForbidden()
            ->assertJson([
                'success' => false,
                'message' => 'Akses ditolak. Anda tidak memiliki hak akses yang sesuai.',
            ]);
    }

    public function test_report_by_category_can_filter_by_date_range(): void
    {
        $admin = $this->createAdmin();

        $this->createComplaint(
            complaintDate: '2026-09-02 10:00:00'
        );

        $this->createComplaint(
            complaintDate: '2026-09-03 10:00:00'
        );

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/reports/by-category?start_date=2026-09-02&end_date=2026-09-02');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.category_id', 1)
            ->assertJsonPath('data.0.total', 1)
            ->assertJsonPath('data.0.category.category_name', 'Upah Kerja');
    }

    public function test_report_by_company_size_returns_complaint_counts_by_size(): void
    {
        $admin = $this->createAdmin();

        $this->createComplaint(jumlahNaker: 25);
        $this->createComplaint(jumlahNaker: 10);
        $this->createComplaint(jumlahNaker: 150);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/reports/by-company-size');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.Mikro', 0)
            ->assertJsonPath('data.Kecil', 1)
            ->assertJsonPath('data.Menengah', 1)
            ->assertJsonPath('data.Besar', 1);
    }

    public function test_export_csv_returns_complaints(): void
    {
        $admin = $this->createAdmin();

        $this->createComplaint();

        $response = $this->actingAs($admin)
            ->get('/api/v1/reports/export/csv');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8');

        $content = $response->streamedContent();

        $this->assertStringContainsString('Nomor Tiket', $content);
        $this->assertStringContainsString('Deskripsi', $content);
        $this->assertStringContainsString('DIPROSES', $content);
        $this->assertStringContainsString('Pengaduan untuk pengujian dashboard report.', $content);
    }

    public function test_export_csv_can_filter_by_status(): void
    {
        $admin = $this->createAdmin();

        $processed = $this->createComplaint('DIPROSES');
        $completed = $this->createComplaint('SELESAI');

        $response = $this->actingAs($admin)
            ->get('/api/v1/reports/export/csv?status=DIPROSES');

        $response->assertOk();

        $content = $response->streamedContent();

        $this->assertStringContainsString($processed->ticket_number, $content);
        $this->assertStringNotContainsString($completed->ticket_number, $content);
    }

    public function test_export_csv_can_filter_by_date_range(): void
    {
        $admin = $this->createAdmin();

        $included = $this->createComplaint(
            complaintDate: '2026-09-02 10:00:00'
        );

        $excluded = $this->createComplaint(
            complaintDate: '2026-09-03 10:00:00'
        );

        $response = $this->actingAs($admin)
            ->get('/api/v1/reports/export/csv?start_date=2026-09-02&end_date=2026-09-02');

        $response->assertOk();

        $content = $response->streamedContent();

        $this->assertStringContainsString($included->ticket_number, $content);
        $this->assertStringNotContainsString($excluded->ticket_number, $content);
    }

    public function test_export_pdf_renders_horizontal_bar_charts(): void
    {
        $admin = $this->createAdmin();

        $this->createComplaint(jumlahNaker: 25);

        $response = $this->actingAs($admin)
            ->get('/api/v1/reports/export/pdf');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-', $response->streamedContent());

        $chartHtml = (new ReflectionMethod(ReportService::class, 'renderBarChart'))
            ->invoke(new ReportService, 'Grafik Uji', ['Upah Kerja' => 3]);

        $this->assertStringContainsString('width:30%;', $chartHtml);
        $this->assertStringNotContainsString('height:', $chartHtml);
    }

    public function test_export_pdf_chart_includes_categories_without_complaints(): void
    {
        $this->createComplaint();

        ComplaintCategory::create([
            'category_code' => 'K3',
            'category_name' => 'Keselamatan Kerja',
        ]);

        $byCategory = (new ReflectionMethod(ReportService::class, 'getReportData'))
            ->invoke(new ReportService, []);

        $this->assertSame(
            ['Upah Kerja' => 1, 'Keselamatan Kerja' => 0],
            $byCategory['byCategory']
        );
    }

    /**
     * Baca XML sheet pertama dari respons unduhan .xlsx.
     */
    private function readXlsxSheet(TestResponse $response): string
    {
        $path = $response->baseResponse->getFile()->getPathname();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($path);

        $this->assertNotFalse($sheet);

        return $sheet;
    }

    public function test_export_excel_daily_includes_only_that_day(): void
    {
        $admin = $this->createAdmin();

        $included = $this->createComplaint(complaintDate: '2026-09-15 23:59:59');
        $before = $this->createComplaint(complaintDate: '2026-09-14 23:59:59');
        $after = $this->createComplaint(complaintDate: '2026-09-16 00:00:00');

        $response = $this->actingAs($admin)
            ->get('/api/v1/reports/export/excel?period=daily&date=2026-09-15');

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertDownload('Report_Pengaduan_2026-09-15.xlsx');

        $sheet = $this->readXlsxSheet($response);

        $this->assertStringContainsString('Periode: 15 September 2026 (1 data)', $sheet);
        $this->assertStringContainsString('No. Tiket', $sheet);
        $this->assertStringContainsString('081234567890', $sheet);
        $this->assertStringContainsString($included->ticket_number, $sheet);
        $this->assertStringNotContainsString($before->ticket_number, $sheet);
        $this->assertStringNotContainsString($after->ticket_number, $sheet);
    }

    public function test_export_excel_monthly_includes_only_that_month(): void
    {
        $admin = $this->createAdmin();

        $included = $this->createComplaint(complaintDate: '2026-09-30 23:59:59');
        $before = $this->createComplaint(complaintDate: '2026-08-31 23:59:59');
        $after = $this->createComplaint(complaintDate: '2026-10-01 00:00:00');

        $response = $this->actingAs($admin)
            ->get('/api/v1/reports/export/excel?period=monthly&year=2026&month=9');

        $response->assertOk()
            ->assertDownload('Report_Pengaduan_2026-09.xlsx');

        $sheet = $this->readXlsxSheet($response);

        $this->assertStringContainsString('Periode: September 2026 (1 data)', $sheet);
        $this->assertStringContainsString($included->ticket_number, $sheet);
        $this->assertStringNotContainsString($before->ticket_number, $sheet);
        $this->assertStringNotContainsString($after->ticket_number, $sheet);
    }

    public function test_export_excel_quarterly_covers_three_months_of_the_quarter(): void
    {
        $admin = $this->createAdmin();

        $july = $this->createComplaint(complaintDate: '2026-07-01 00:00:00');
        $september = $this->createComplaint(complaintDate: '2026-09-30 23:59:59');
        $june = $this->createComplaint(complaintDate: '2026-06-30 23:59:59');
        $october = $this->createComplaint(complaintDate: '2026-10-01 00:00:00');

        $response = $this->actingAs($admin)
            ->get('/api/v1/reports/export/excel?period=quarterly&year=2026&quarter=3');

        $response->assertOk()
            ->assertDownload('Report_Pengaduan_2026-TW3.xlsx');

        $sheet = $this->readXlsxSheet($response);

        $this->assertStringContainsString('Periode: Triwulan III 2026 (Juli – September) (2 data)', $sheet);
        $this->assertStringContainsString($july->ticket_number, $sheet);
        $this->assertStringContainsString($september->ticket_number, $sheet);
        $this->assertStringNotContainsString($june->ticket_number, $sheet);
        $this->assertStringNotContainsString($october->ticket_number, $sheet);
    }

    public function test_export_excel_yearly_covers_whole_year(): void
    {
        $admin = $this->createAdmin();

        $january = $this->createComplaint(complaintDate: '2026-01-01 00:00:00');
        $december = $this->createComplaint(complaintDate: '2026-12-31 23:59:59');
        $nextYear = $this->createComplaint(complaintDate: '2027-01-01 00:00:00');

        $response = $this->actingAs($admin)
            ->get('/api/v1/reports/export/excel?period=yearly&year=2026');

        $response->assertOk()
            ->assertDownload('Report_Pengaduan_2026.xlsx');

        $sheet = $this->readXlsxSheet($response);

        $this->assertStringContainsString('Periode: Tahun 2026 (2 data)', $sheet);
        $this->assertStringContainsString($january->ticket_number, $sheet);
        $this->assertStringContainsString($december->ticket_number, $sheet);
        $this->assertStringNotContainsString($nextYear->ticket_number, $sheet);
    }

    public function test_export_excel_returns_not_found_when_period_has_no_data(): void
    {
        $admin = $this->createAdmin();

        $this->createComplaint(complaintDate: '2026-09-02 10:00:00');

        $this->actingAs($admin)
            ->getJson('/api/v1/reports/export/excel?period=quarterly&year=2026&quarter=1')
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    public function test_export_excel_validates_period_parameters(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin)
            ->getJson('/api/v1/reports/export/excel')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['period']);

        $this->actingAs($admin)
            ->getJson('/api/v1/reports/export/excel?period=weekly')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['period']);

        $this->actingAs($admin)
            ->getJson('/api/v1/reports/export/excel?period=daily&date=15-09-2026')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);

        $this->actingAs($admin)
            ->getJson('/api/v1/reports/export/excel?period=monthly&year=2026')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['month']);

        $this->actingAs($admin)
            ->getJson('/api/v1/reports/export/excel?period=quarterly&year=2026&quarter=5')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['quarter']);

        $this->actingAs($admin)
            ->getJson('/api/v1/reports/export/excel?period=yearly')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['year']);
    }

    public function test_report_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/dashboard/overview')
            ->assertUnauthorized();

        $this->getJson('/api/v1/reports/by-category')
            ->assertUnauthorized();

        $this->getJson('/api/v1/reports/by-company-size')
            ->assertUnauthorized();

        $this->get('/api/v1/reports/export/csv')
            ->assertUnauthorized();

        $this->get('/api/v1/reports/export/excel?period=yearly&year=2026')
            ->assertUnauthorized();
    }
}
