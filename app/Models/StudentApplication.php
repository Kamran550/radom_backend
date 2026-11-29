<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Carbon\CarbonInterface;

class StudentApplication extends Model
{
    use HasFactory, SoftDeletes;
    protected $fillable = [
        'application_id',
        'first_name',
        'last_name',
        'father_name',
        'gender',
        'date_of_birth',
        'place_of_birth',
        'nationality',
        'native_language',
        'phone',
        'email',
        'country',
        'city',
        'address_line',
        'photo_id_path',
        'profile_photo_path',
        'high_school_diploma_path',
        'high_school_transcript_path',
        'bachelor_diploma_path',
        'bachelor_transcript_path',
        'master_diploma_path',
        'master_transcript_path',
        
        'student_number',
        'passport_number',
        'study_language',
        'application_number',
        'diploma_number',
        'diploma_text',
        'current_university',
        'current_course',
        'graduation_year',
        'registered_at',
        'course_start_date',
    ];

    protected $hidden = [
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'date_of_birth' => 'date',
        'diploma_text' => 'array',
        'registered_at' => 'date',
        'course_start_date' => 'date',
    ];

    /**
     * Sertifikat (qeydiyyat) tarixindən tələbənin kursunun başladığı dönəmi tapır.
     *  - aprel–noyabr → həmin ilin 1 sentyabrı (payız dönəmi)
     *  - dekabr       → növbəti ilin 1 martı (ara dönəm)
     *  - yanvar–mart  → həmin ilin 1 martı (ara dönəm)
     */
    public static function resolveCourseStartDate(CarbonInterface $date): Carbon
    {
        $month = (int) $date->month;
        $year = (int) $date->year;

        if ($month >= 4 && $month <= 11) {
            return Carbon::create($year, 9, 1)->startOfDay();
        }

        if ($month === 12) {
            return Carbon::create($year + 1, 3, 1)->startOfDay();
        }

        return Carbon::create($year, 3, 1)->startOfDay();
    }

    /**
     * Məzun olacağı təqvim ili (graduation_year).
     * İl = kursun başladığı il + qalan kurs sayı (duration − current_course + 1).
     * Məs. 3 illik: 2026 sentyabr → 2029 (iyun), 2026 mart → 2029 (dekabr).
     * Transfer 4 illik, 2-ci kurs, 2026 sentyabr → 2029.
     */
    public static function calculateGraduationYear(CarbonInterface $courseStartDate, int $entryCourse, int $duration): int
    {
        $remainingYears = max(1, $duration - max(1, $entryCourse) + 1);

        return (int) $courseStartDate->year + $remainingYears;
    }

    /**
     * Məzun olma tarixi: payız qəbulu (sentyabr) → həmin ilin 1 iyunu,
     * yaz qəbulu (mart) → həmin ilin 1 dekabrı.
     */
    public static function calculateGraduationDate(CarbonInterface $courseStartDate, int $entryCourse, int $duration): Carbon
    {
        $year = self::calculateGraduationYear($courseStartDate, $entryCourse, $duration);
        $isAutumnIntake = $courseStartDate->month >= 6;

        return Carbon::create($year, $isAutumnIntake ? 6 : 12, 1)->startOfDay();
    }

    /**
     * Kursun başlanğıc tarixi; hələ təyin olunmayıbsa registered_at (yoxsa bu gün) əsasında.
     */
    protected function effectiveCourseStartDate(): Carbon
    {
        return $this->course_start_date
            ? Carbon::parse($this->course_start_date)->startOfDay()
            : self::resolveCourseStartDate($this->registered_at ?? now());
    }

    protected function programDuration(): int
    {
        return (int) ($this->application?->program?->degree?->duration ?? 0);
    }

    /**
     * Sertifikat üçün məzuniyyət ili mətni: "{il}-{il+1}", məs. "2029-2030".
     * Proqram müddəti tapılmasa saxlanılan graduation_year istifadə olunur.
     */
    public function graduationAcademicYear(): ?string
    {
        $duration = $this->programDuration();

        if ($duration > 0) {
            $year = self::calculateGraduationYear($this->effectiveCourseStartDate(), (int) ($this->current_course ?: 1), $duration);
        } elseif ($this->graduation_year) {
            $year = (int) $this->graduation_year;
        } else {
            return null;
        }

        return $year . '-' . ($year + 1);
    }

    /**
     * Tələbənin bu gün hansı kursda olduğunu hesablayır.
     * current_course = bizdə başladığı kurs (transferdə 2, 3...; adidə 1).
     * Hər tam il keçdikcə kurs 1 artır (payız: 1 sentyabr, yaz: 1 mart).
     * Kurs proqram müddətini keçmir (son kursdan sonra isGraduated() işləyir).
     */
    public function academicCourse(): int
    {
        $entryCourse = (int) ($this->current_course ?: 1);

        if (!$this->course_start_date) {
            return $entryCourse;
        }

        $startDate = Carbon::parse($this->course_start_date)->startOfDay();
        $today = now()->startOfDay();

        if ($today->lt($startDate)) {
            return $entryCourse;
        }

        $course = $entryCourse + (int) $startDate->diffInYears($today);
        $duration = $this->programDuration();

        return $duration > 0 ? min($course, max($duration, $entryCourse)) : $course;
    }

    /**
     * Məzun olma tarixi (iyun / dekabr) çatıbsa tələbə məzun sayılır.
     */
    public function isGraduated(): bool
    {
        $duration = $this->programDuration();

        if ($duration <= 0 || !$this->course_start_date) {
            return false;
        }

        $graduationDate = self::calculateGraduationDate(
            Carbon::parse($this->course_start_date),
            (int) ($this->current_course ?: 1),
            $duration
        );

        return now()->startOfDay()->gte($graduationDate);
    }

    /**
     * Sertifikat və admin paneli üçün kurs mətni.
     */
    public function academicCourseLabel(string $lang = 'EN'): string
    {
        $lang = strtoupper($lang);
        $graduated = $this->isGraduated();
        $course = $this->academicCourse();

        if ($lang === 'TR') {
            return $graduated ? 'MEZUN' : "DERS AŞAMASI ({$course} SINIF)";
        }

        if ($graduated) {
            return 'Graduated';
        }

        $ordinal = match (true) {
            in_array($course % 100, [11, 12, 13], true) => $course . 'th',
            $course % 10 === 1 => $course . 'st',
            $course % 10 === 2 => $course . 'nd',
            $course % 10 === 3 => $course . 'rd',
            default => $course . 'th',
        };

        $title = match ($course) {
            1 => 'Freshman',
            2 => 'Sophomore',
            3 => 'Junior',
            4 => 'Senior',
            default => null,
        };

        return $title ? "{$title} ({$ordinal} Grade)" : "{$ordinal} Grade";
    }

    /**
     * Get the application that owns the student application.
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * Generate a unique verification code for the acceptance letter.
     */

    /**
     * Get verification URL for the acceptance letter.
     */
    public function getVerificationUrl(?string $verificationCode = null): string
    {
        $domain = config('app.verify_domain', 'validate.radomuniversity.pl');
        $url = "https://{$domain}";

        if ($verificationCode) {
            $url .= '/' . urlencode($verificationCode);
        }

        return $url;
    }
}
