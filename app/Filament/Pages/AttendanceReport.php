<?php

namespace App\Filament\Pages;

use App\Exports\AlumniExport;
use App\Exports\DailyAttendanceExport;
use App\Exports\MonthlyAttendanceExport;
use App\Exports\StudentExport;
use App\Exports\TeacherExport;
use App\Models\Alumni;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\Teacher;
use App\Models\User;
use App\Services\ReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class AttendanceReport extends Page
{
    protected string $view = 'filament.pages.attendance-report';

    protected static string|\UnitEnum|null $navigationGroup = 'Laporan & Monitoring';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static ?int $navigationSort = 1;

    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        if (in_array($user->role, ['super_admin', 'admin'], true)) {
            if ($user->role === 'admin' && $user->school?->status !== 'active') {
                return false;
            }

            return $user->hasFeature('has_export');
        }

        return $user->role === 'teacher'
            && $user->school?->status === 'active'
            && $user->hasFeature('has_presensi')
            && $user->hasFeature('has_export');
    }

    public static function getNavigationLabel(): string
    {
        return self::isAdminOrSuperAdmin() ? 'Laporan' : 'Laporan Presensi';
    }

    public function getTitle(): string
    {
        return self::isAdminOrSuperAdmin() ? 'Laporan' : 'Laporan Presensi';
    }

    public function getHeading(): string
    {
        return self::isAdminOrSuperAdmin() ? 'Pusat Laporan' : 'Laporan Presensi';
    }

    protected static function isAdminOrSuperAdmin(): bool
    {
        return in_array(auth()->user()?->role, ['super_admin', 'admin'], true);
    }

    protected function getAvailableCategories(): array
    {
        $user = auth()->user();
        $categories = [];

        if ($user?->hasFeature('has_presensi')) {
            $categories['attendance'] = 'Laporan Presensi';
        }

        if (self::isAdminOrSuperAdmin()) {
            $categories['student'] = 'Laporan Data Siswa';
            $categories['teacher'] = 'Laporan Data Guru';
            $categories['alumni'] = 'Laporan Data Alumni';
        }

        return $categories;
    }

    public function mount(): void
    {
        $user = auth()->user();
        $categories = $this->getAvailableCategories();
        $defaultCategory = array_key_first($categories) ?? 'attendance';

        $defaultSchoolId = $user?->role === 'super_admin'
            ? School::orderBy('name')->value('id')
            : $user?->school_id;

        $this->form->fill([
            'report_category' => $defaultCategory,
            'school_id' => $defaultSchoolId,
            'type' => 'daily',
            'class_id' => null,
            'student_id' => null,
            'date' => now()->toDateString(),
            'month' => now()->month,
            'year' => now()->year,
            'student_class_id' => null,
            'student_status' => null,
            'teacher_status' => null,
            'graduation_year' => null,
            'verification_status' => null,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $isSuperAdmin = auth()->user()?->role === 'super_admin';

        return $schema
            ->schema([
                Grid::make([
                    'default' => 1,
                    'md' => 2,
                    'xl' => 4,
                ])
                    ->schema([
                        Select::make('report_category')
                            ->label('Kategori Laporan')
                            ->options(fn () => $this->getAvailableCategories())
                            ->native(false)
                            ->live()
                            ->required()
                            ->visible(fn () => count($this->getAvailableCategories()) > 1),

                        Select::make('school_id')
                            ->label('Sekolah')
                            ->options(fn () => School::orderBy('name')->pluck('name', 'id'))
                            ->placeholder(fn (callable $get) => $get('report_category') === 'attendance' ? 'Pilih Sekolah' : 'Semua Sekolah')
                            ->searchable()
                            ->native(false)
                            ->live()
                            ->nullable()
                            ->visible($isSuperAdmin)
                            ->afterStateUpdated(function (callable $set) {
                                $set('class_id', null);
                                $set('student_id', null);
                                $set('student_class_id', null);
                            }),

                        // ── Filter Laporan Presensi ────────────────────────────────────
                        Select::make('type')
                            ->label('Periode Presensi')
                            ->options([
                                'daily' => 'Harian',
                                'monthly' => 'Bulanan',
                            ])
                            ->native(false)
                            ->live()
                            ->required()
                            ->visible(fn (callable $get) => ($get('report_category') ?? 'attendance') === 'attendance'),

                        Select::make('class_id')
                            ->label('Kelas')
                            ->options(function (callable $get) {
                                $schoolId = $this->resolveSchoolId($get('school_id'));

                                return StudentClass::query()
                                    ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
                                    ->orderBy('name')
                                    ->pluck('name', 'id');
                            })
                            ->placeholder('Pilih Kelas')
                            ->searchable()
                            ->native(false)
                            ->live()
                            ->required()
                            ->visible(fn (callable $get) => ($get('report_category') ?? 'attendance') === 'attendance')
                            ->afterStateUpdated(fn ($state, callable $set) => $set('student_id', null)),

                        Select::make('student_id')
                            ->label('Siswa')
                            ->options(fn (callable $get) => Student::where('class_id', $get('class_id'))->orderBy('name')->pluck('name', 'id'))
                            ->placeholder('Semua Siswa')
                            ->searchable()
                            ->native(false)
                            ->live()
                            ->nullable()
                            ->visible(fn (callable $get) => ($get('report_category') ?? 'attendance') === 'attendance' && $get('type') === 'monthly' && filled($get('class_id'))),

                        DatePicker::make('date')
                            ->label('Tanggal')
                            ->required()
                            ->live()
                            ->visible(fn (callable $get) => ($get('report_category') ?? 'attendance') === 'attendance' && $get('type') === 'daily'),

                        Select::make('month')
                            ->label('Bulan')
                            ->options([
                                1 => 'Januari',
                                2 => 'Februari',
                                3 => 'Maret',
                                4 => 'April',
                                5 => 'Mei',
                                6 => 'Juni',
                                7 => 'Juli',
                                8 => 'Agustus',
                                9 => 'September',
                                10 => 'Oktober',
                                11 => 'November',
                                12 => 'Desember',
                            ])
                            ->native(false)
                            ->required()
                            ->live()
                            ->visible(fn (callable $get) => ($get('report_category') ?? 'attendance') === 'attendance' && $get('type') === 'monthly'),

                        Select::make('year')
                            ->label('Tahun')
                            ->options(array_combine(range(2020, 2030), range(2020, 2030)))
                            ->native(false)
                            ->required()
                            ->live()
                            ->visible(fn (callable $get) => ($get('report_category') ?? 'attendance') === 'attendance' && $get('type') === 'monthly'),

                        // ── Filter Laporan Data Siswa ──────────────────────────────────
                        Select::make('student_class_id')
                            ->label('Kelas')
                            ->options(function (callable $get) {
                                $schoolId = $this->resolveSchoolId($get('school_id'));

                                return StudentClass::query()
                                    ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
                                    ->orderBy('name')
                                    ->pluck('name', 'id');
                            })
                            ->placeholder('Semua Kelas')
                            ->searchable()
                            ->native(false)
                            ->live()
                            ->nullable()
                            ->visible(fn (callable $get) => $get('report_category') === 'student'),

                        Select::make('student_status')
                            ->label('Status Siswa')
                            ->options([
                                'active' => 'Aktif',
                                'inactive' => 'Tidak Aktif',
                                'graduated' => 'Lulus',
                            ])
                            ->placeholder('Semua Status')
                            ->native(false)
                            ->live()
                            ->nullable()
                            ->visible(fn (callable $get) => $get('report_category') === 'student'),

                        // ── Filter Laporan Data Guru ───────────────────────────────────
                        Select::make('teacher_status')
                            ->label('Status Guru')
                            ->options([
                                'active' => 'Aktif',
                                'inactive' => 'Tidak Aktif',
                                'retired' => 'Pensiun',
                            ])
                            ->placeholder('Semua Status')
                            ->native(false)
                            ->live()
                            ->nullable()
                            ->visible(fn (callable $get) => $get('report_category') === 'teacher'),

                        // ── Filter Laporan Data Alumni ─────────────────────────────────
                        Select::make('graduation_year')
                            ->label('Tahun Lulus')
                            ->options(array_combine(
                                range((int) date('Y'), 2000),
                                range((int) date('Y'), 2000)
                            ))
                            ->placeholder('Semua Tahun')
                            ->searchable()
                            ->native(false)
                            ->live()
                            ->nullable()
                            ->visible(fn (callable $get) => $get('report_category') === 'alumni'),

                        Select::make('verification_status')
                            ->label('Status Verifikasi')
                            ->options([
                                'verified' => 'Terverifikasi',
                                'pending' => 'Menunggu Verifikasi',
                                'rejected' => 'Ditolak',
                            ])
                            ->placeholder('Semua Status')
                            ->native(false)
                            ->live()
                            ->nullable()
                            ->visible(fn (callable $get) => $get('report_category') === 'alumni'),
                    ]),
            ])
            ->statePath('data');
    }

    protected function resolveSchoolId($inputSchoolId = null): ?int
    {
        $user = auth()->user();

        if ($user?->role === 'super_admin') {
            $raw = $inputSchoolId ?? ($this->data['school_id'] ?? null);

            return filled($raw) ? (int) $raw : null;
        }

        return $user?->school_id ? (int) $user->school_id : null;
    }

    protected function resolveSchoolModel(?int $schoolId): ?School
    {
        if ($schoolId) {
            return School::find($schoolId);
        }

        return null;
    }

    protected function getSchoolLetterhead(?School $school): array
    {
        return [
            'school_name' => $school?->name ?? 'Semua Sekolah (SIMPAD)',
            'school_address' => $school?->address ?? 'Sistem Informasi Manajemen Presensi & Alumni Digital',
            'school_phone' => $school?->phone ?? '-',
            'school_email' => $school?->email ?? null,
            'school_logo' => $school?->logo ?? null,
        ];
    }

    public function getActiveCategory(): string
    {
        return $this->data['report_category'] ?? 'attendance';
    }

    public function getReport(): ?array
    {
        return match ($this->getActiveCategory()) {
            'attendance' => $this->getAttendanceReport(),
            'student' => $this->getStudentReport(),
            'teacher' => $this->getTeacherReport(),
            'alumni' => $this->getAlumniReport(),
            default => null,
        };
    }

    protected function getAttendanceReport(): ?array
    {
        $classId = $this->data['class_id'] ?? null;
        if (! $classId) {
            return null;
        }

        $service = app(ReportService::class);
        $schoolId = DB::table('classes')->where('id', $classId)->value('school_id');

        if (! $schoolId) {
            return null;
        }

        try {
            if (($this->data['type'] ?? 'daily') === 'daily') {
                $date = $this->data['date'] ?? now()->toDateString();

                return $service->getDailyReport($date, (int) $classId, (int) $schoolId);
            }

            $month = (int) ($this->data['month'] ?? now()->month);
            $year = (int) ($this->data['year'] ?? now()->year);
            $studentId = filled($this->data['student_id'] ?? null) ? (int) $this->data['student_id'] : null;

            return $service->getMonthlyReport($month, $year, (int) $classId, (int) $schoolId, $studentId);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function getStudentReport(): array
    {
        $schoolId = $this->resolveSchoolId();
        $school = $this->resolveSchoolModel($schoolId);
        $classId = filled($this->data['student_class_id'] ?? null) ? (int) $this->data['student_class_id'] : null;
        $status = filled($this->data['student_status'] ?? null) ? (string) $this->data['student_status'] : null;

        $class = $classId ? StudentClass::find($classId) : null;
        $className = $class?->name;
        $statusLabel = match ($status) {
            'active' => 'Aktif',
            'inactive' => 'Tidak Aktif',
            'graduated' => 'Lulus',
            default => 'Semua Status',
        };

        $query = Student::with(['class', 'parent'])
            ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->when($classId, fn ($q) => $q->where('class_id', $classId))
            ->when($status, fn ($q) => $q->where('status', $status));

        $studentUsers = User::where('role', 'student')
            ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->get(['name', 'email']);

        $emailByName = $studentUsers->pluck('email', 'name');
        $emailByEmail = $studentUsers->pluck('email', 'email');

        $rows = $query->orderBy('name')->get()->map(function (Student $st) use ($emailByName, $emailByEmail) {
            $email = $emailByEmail[$st->nis] ?? $emailByName[$st->name] ?? '-';

            return [
                'nis' => $st->nis,
                'nisn' => $st->nisn,
                'name' => $st->name,
                'gender' => $st->gender,
                'birth_date' => $st->birth_date,
                'class_name' => $st->class?->name ?? '-',
                'parent_phone' => $st->parent_phone ?: ($st->parent?->phone ?? '-'),
                'email' => $email,
                'status' => $st->status,
            ];
        })->values()->all();

        $summary = [
            'total' => count($rows),
            'active' => count(array_filter($rows, fn ($r) => ($r['status'] ?? '') === 'active')),
            'graduated' => count(array_filter($rows, fn ($r) => ($r['status'] ?? '') === 'graduated')),
            'inactive' => count(array_filter($rows, fn ($r) => ($r['status'] ?? '') === 'inactive')),
            'male' => count(array_filter($rows, fn ($r) => ($r['gender'] ?? '') === 'male')),
            'female' => count(array_filter($rows, fn ($r) => ($r['gender'] ?? '') === 'female')),
        ];

        return array_merge($this->getSchoolLetterhead($school), [
            'school' => $school,
            'class_name' => $className,
            'status_label' => $statusLabel,
            'student_list' => $rows,
            'summary' => $summary,
        ]);
    }

    protected function getTeacherReport(): array
    {
        $schoolId = $this->resolveSchoolId();
        $school = $this->resolveSchoolModel($schoolId);
        $status = filled($this->data['teacher_status'] ?? null) ? (string) $this->data['teacher_status'] : null;

        $statusLabel = match ($status) {
            'active' => 'Aktif',
            'inactive' => 'Tidak Aktif',
            'retired' => 'Pensiun',
            default => 'Semua Status',
        };

        $rows = Teacher::with(['user'])
            ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->orderBy('name')
            ->get()
            ->map(function (Teacher $tc) {
                return [
                    'nip' => $tc->nip,
                    'name' => $tc->name,
                    'gender' => $tc->gender,
                    'phone' => $tc->phone ?: ($tc->user?->phone ?? '-'),
                    'field_of_study' => $tc->field_of_study,
                    'employment_status' => $tc->employment_status,
                    'education_level' => $tc->education_level,
                    'university' => $tc->university,
                    'email' => $tc->user?->email ?? '-',
                    'status' => $tc->status,
                ];
            })
            ->values()
            ->all();

        $summary = [
            'total' => count($rows),
            'active' => count(array_filter($rows, fn ($r) => ($r['status'] ?? '') === 'active')),
            'pns_pppk' => count(array_filter($rows, fn ($r) => in_array($r['employment_status'] ?? '', ['pns', 'pppk'], true))),
            'other_emp' => count(array_filter($rows, fn ($r) => ! in_array($r['employment_status'] ?? '', ['pns', 'pppk'], true))),
            'male' => count(array_filter($rows, fn ($r) => ($r['gender'] ?? '') === 'male')),
            'female' => count(array_filter($rows, fn ($r) => ($r['gender'] ?? '') === 'female')),
        ];

        return array_merge($this->getSchoolLetterhead($school), [
            'school' => $school,
            'status_label' => $statusLabel,
            'teacher_list' => $rows,
            'summary' => $summary,
        ]);
    }

    protected function getAlumniReport(): array
    {
        $schoolId = $this->resolveSchoolId();
        $school = $this->resolveSchoolModel($schoolId);
        $graduationYear = filled($this->data['graduation_year'] ?? null) ? (string) $this->data['graduation_year'] : null;
        $verificationStatus = filled($this->data['verification_status'] ?? null) ? (string) $this->data['verification_status'] : null;

        $rows = Alumni::query()
            ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
            ->when($graduationYear, fn ($q) => $q->where('graduation_year', $graduationYear))
            ->when($verificationStatus, fn ($q) => $q->where('verification_status', $verificationStatus))
            ->orderBy('name')
            ->get()
            ->toArray();

        $summary = [
            'total' => count($rows),
            'verified' => count(array_filter($rows, fn ($r) => ($r['verification_status'] ?? '') === 'verified')),
            'pending' => count(array_filter($rows, fn ($r) => ($r['verification_status'] ?? '') === 'pending')),
            'rejected' => count(array_filter($rows, fn ($r) => ($r['verification_status'] ?? '') === 'rejected')),
            'male' => count(array_filter($rows, fn ($r) => ($r['gender'] ?? '') === 'male')),
            'female' => count(array_filter($rows, fn ($r) => ($r['gender'] ?? '') === 'female')),
        ];

        return array_merge($this->getSchoolLetterhead($school), [
            'school' => $school,
            'graduation_year' => $graduationYear,
            'verification_status' => $verificationStatus,
            'alumni_list' => $rows,
            'summary' => $summary,
        ]);
    }

    public function exportExcel()
    {
        $category = $this->getActiveCategory();
        $report = $this->getReport();

        if (! $report) {
            Notification::make()->title('Data tidak tersedia untuk diekspor.')->danger()->send();

            return null;
        }

        if ($category === 'attendance') {
            $className = $report['class']['name'] ?? 'Kelas';
            $class = StudentClass::with('school')->find($this->data['class_id'] ?? null);
            $school = $class?->school;
            $safeClass = Str::slug($className, '_');

            Notification::make()
                ->title('Ekspor Berhasil')
                ->body('Laporan presensi berhasil diunduh dalam format Excel (.xlsx).')
                ->success()
                ->send();

            if (($this->data['type'] ?? 'daily') === 'daily') {
                $date = $report['date'];
                $filename = "laporan_presensi_harian_{$safeClass}_{$date}.xlsx";

                return Excel::download(
                    new DailyAttendanceExport(
                        $report['students'],
                        "Harian {$className}",
                        $school ?: ($report['school_name'] ?? 'Sekolah'),
                        $className,
                        Carbon::parse($date)->locale('id')->isoFormat('D MMMM Y')
                    ),
                    $filename
                );
            }

            $monthName = Carbon::createFromDate($this->data['year'], $this->data['month'], 1)->format('M');
            $filename = "laporan_presensi_bulanan_{$safeClass}_{$monthName}_{$this->data['year']}.xlsx";

            return Excel::download(
                new MonthlyAttendanceExport(
                    $report['students'],
                    "Bulanan {$className}",
                    $school ?: ($report['school_name'] ?? 'Sekolah'),
                    $className,
                    Carbon::createFromDate($this->data['year'], $this->data['month'], 1)->locale('id')->isoFormat('MMMM Y')
                ),
                $filename
            );
        }

        $dateStamp = now()->format('Y-m-d');

        if ($category === 'student') {
            Notification::make()
                ->title('Ekspor Berhasil')
                ->body('Laporan data siswa berhasil diunduh dalam format Excel (.xlsx).')
                ->success()
                ->send();

            return Excel::download(
                new StudentExport(
                    $report['student_list'],
                    'Data Siswa',
                    $report['school'] ?: $report['school_name'],
                    $report['class_name'],
                    $report['status_label']
                ),
                "laporan_data_siswa_{$dateStamp}.xlsx"
            );
        }

        if ($category === 'teacher') {
            Notification::make()
                ->title('Ekspor Berhasil')
                ->body('Laporan data guru berhasil diunduh dalam format Excel (.xlsx).')
                ->success()
                ->send();

            return Excel::download(
                new TeacherExport(
                    $report['teacher_list'],
                    'Data Guru',
                    $report['school'] ?: $report['school_name'],
                    $report['status_label']
                ),
                "laporan_data_guru_{$dateStamp}.xlsx"
            );
        }

        if ($category === 'alumni') {
            Notification::make()
                ->title('Ekspor Berhasil')
                ->body('Laporan data alumni berhasil diunduh dalam format Excel (.xlsx).')
                ->success()
                ->send();

            return Excel::download(
                new AlumniExport(
                    $report['alumni_list'],
                    'Data Alumni',
                    $report['school'] ?: $report['school_name'],
                    $report['graduation_year'],
                    $report['verification_status']
                ),
                "laporan_data_alumni_{$dateStamp}.xlsx"
            );
        }

        return null;
    }

    public function exportPdf()
    {
        $category = $this->getActiveCategory();
        $report = $this->getReport();

        if (! $report) {
            Notification::make()->title('Data tidak tersedia untuk diekspor.')->danger()->send();

            return null;
        }

        if ($category === 'attendance') {
            $className = $report['class']['name'] ?? 'Kelas';
            $safeClass = Str::slug($className, '_');
            $class = StudentClass::with('school')->find($this->data['class_id'] ?? null);
            $pdfData = array_merge($report, $this->getSchoolLetterhead($class?->school));

            Notification::make()
                ->title('Ekspor Berhasil')
                ->body('Laporan presensi berhasil diunduh dalam format PDF.')
                ->success()
                ->send();

            if (($this->data['type'] ?? 'daily') === 'daily') {
                $date = $report['date'];
                $filename = "laporan_presensi_harian_{$safeClass}_{$date}.pdf";
                $pdf = Pdf::loadView('pdf.daily-attendance', $pdfData);

                return response()->streamDownload(
                    fn () => print($pdf->output()),
                    $filename
                );
            }

            $monthName = Carbon::createFromDate($this->data['year'], $this->data['month'], 1)->format('M');
            $filename = "laporan_presensi_bulanan_{$safeClass}_{$monthName}_{$this->data['year']}.pdf";
            $pdf = Pdf::loadView('pdf.monthly-attendance', $pdfData);

            return response()->streamDownload(
                fn () => print($pdf->output()),
                $filename
            );
        }

        $dateStamp = now()->format('Y-m-d');

        if ($category === 'student') {
            Notification::make()
                ->title('Ekspor Berhasil')
                ->body('Laporan data siswa berhasil diunduh dalam format PDF.')
                ->success()
                ->send();

            $pdf = Pdf::loadView('pdf.student', $report);

            return response()->streamDownload(
                fn () => print($pdf->output()),
                "laporan_data_siswa_{$dateStamp}.pdf"
            );
        }

        if ($category === 'teacher') {
            Notification::make()
                ->title('Ekspor Berhasil')
                ->body('Laporan data guru berhasil diunduh dalam format PDF.')
                ->success()
                ->send();

            $pdf = Pdf::loadView('pdf.teacher', $report);

            return response()->streamDownload(
                fn () => print($pdf->output()),
                "laporan_data_guru_{$dateStamp}.pdf"
            );
        }

        if ($category === 'alumni') {
            Notification::make()
                ->title('Ekspor Berhasil')
                ->body('Laporan data alumni berhasil diunduh dalam format PDF.')
                ->success()
                ->send();

            $pdf = Pdf::loadView('pdf.alumni', $report);

            return response()->streamDownload(
                fn () => print($pdf->output()),
                "laporan_data_alumni_{$dateStamp}.pdf"
            );
        }

        return null;
    }
}
