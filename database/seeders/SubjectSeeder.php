<?php

namespace Database\Seeders;

use App\Models\Subject;
use Illuminate\Database\Seeder;

/**
 * DepEd K to 12 subjects for Junior High (Grades 7-10) and Senior High (Grades 11-12, academic strands).
 * Weight groups follow DepEd Order No. 8, s. 2015. TVL specialization subjects vary per school and are not seeded.
 */
class SubjectSeeder extends Seeder
{
    private const LANGUAGES_AP_ESP = Subject::WEIGHT_GROUP_JHS_LANGUAGES_AP_ESP;

    private const SCIENCE_MATH = Subject::WEIGHT_GROUP_JHS_SCIENCE_MATH;

    private const MAPEH_EPP_TLE = Subject::WEIGHT_GROUP_JHS_MAPEH_EPP_TLE;

    private const SHS_CORE = Subject::WEIGHT_GROUP_SHS_CORE;

    private const ACADEMIC_OTHER = Subject::WEIGHT_GROUP_SHS_ACADEMIC_OTHER;

    private const IMMERSION_RESEARCH = Subject::WEIGHT_GROUP_SHS_ACADEMIC_IMMERSION_RESEARCH;

    // [name, weekly hours, weight group], keyed on code
    private const JHS_LEARNING_AREAS = [
        'FIL' => ['Filipino', '4.0', self::LANGUAGES_AP_ESP],
        'ENG' => ['English', '4.0', self::LANGUAGES_AP_ESP],
        'MATH' => ['Mathematics', '4.0', self::SCIENCE_MATH],
        'SCI' => ['Science', '4.0', self::SCIENCE_MATH],
        'AP' => ['Araling Panlipunan', '3.0', self::LANGUAGES_AP_ESP],
        'ESP' => ['Edukasyon sa Pagpapakatao', '2.0', self::LANGUAGES_AP_ESP],
        'TLE' => ['Technology and Livelihood Education', '4.0', self::MAPEH_EPP_TLE],
        'MAPEH' => ['Music, Arts, Physical Education and Health', '4.0', self::MAPEH_EPP_TLE],
    ];

    private const SHS_CORE_SUBJECTS = [
        'ORALCOM' => ['Oral Communication in Context', '4.0', self::SHS_CORE],
        'READWRITE' => ['Reading and Writing Skills', '4.0', self::SHS_CORE],
        'KOMPAN' => ['Komunikasyon at Pananaliksik sa Wika at Kulturang Pilipino', '4.0', self::SHS_CORE],
        'PAGBASA' => ["Pagbasa at Pagsusuri ng Iba't Ibang Teksto Tungo sa Pananaliksik", '4.0', self::SHS_CORE],
        '21STLIT' => ['21st Century Literature from the Philippines and the World', '4.0', self::SHS_CORE],
        'CPAR' => ['Contemporary Philippine Arts from the Regions', '4.0', self::SHS_CORE],
        'MIL' => ['Media and Information Literacy', '4.0', self::SHS_CORE],
        'GENMATH' => ['General Mathematics', '4.0', self::SHS_CORE],
        'STATPROB' => ['Statistics and Probability', '4.0', self::SHS_CORE],
        'ELS' => ['Earth and Life Science', '4.0', self::SHS_CORE],
        'EARTHSCI' => ['Earth Science', '4.0', self::SHS_CORE],
        'PHYSCI' => ['Physical Science', '4.0', self::SHS_CORE],
        'DRRR' => ['Disaster Readiness and Risk Reduction', '4.0', self::SHS_CORE],
        'PHILO' => ['Introduction to the Philosophy of the Human Person', '4.0', self::SHS_CORE],
        'UCSP' => ['Understanding Culture, Society and Politics', '4.0', self::SHS_CORE],
        'PERDEV' => ['Personal Development', '4.0', self::SHS_CORE],
        'PEH1' => ['Physical Education and Health 1', '1.0', self::SHS_CORE],
        'PEH2' => ['Physical Education and Health 2', '1.0', self::SHS_CORE],
        'PEH3' => ['Physical Education and Health 3', '1.0', self::SHS_CORE],
        'PEH4' => ['Physical Education and Health 4', '1.0', self::SHS_CORE],
    ];

    private const SHS_APPLIED_SUBJECTS = [
        'EAPP' => ['English for Academic and Professional Purposes', '4.0', self::ACADEMIC_OTHER],
        'PR1' => ['Practical Research 1', '4.0', self::IMMERSION_RESEARCH],
        'PR2' => ['Practical Research 2', '4.0', self::IMMERSION_RESEARCH],
        'FILPL' => ['Filipino sa Piling Larang', '4.0', self::ACADEMIC_OTHER],
        'EMPTECH' => ['Empowerment Technologies', '4.0', self::ACADEMIC_OTHER],
        'ENTREP' => ['Entrepreneurship', '4.0', self::ACADEMIC_OTHER],
        'III' => ['Inquiries, Investigations and Immersion', '4.0', self::IMMERSION_RESEARCH],
    ];

    private const SHS_SPECIALIZED_SUBJECTS = [
        // STEM
        'PRECAL' => ['Pre-Calculus', '4.0', self::ACADEMIC_OTHER],
        'BASCAL' => ['Basic Calculus', '4.0', self::ACADEMIC_OTHER],
        'GENBIO1' => ['General Biology 1', '4.0', self::ACADEMIC_OTHER],
        'GENBIO2' => ['General Biology 2', '4.0', self::ACADEMIC_OTHER],
        'GENCHEM1' => ['General Chemistry 1', '4.0', self::ACADEMIC_OTHER],
        'GENCHEM2' => ['General Chemistry 2', '4.0', self::ACADEMIC_OTHER],
        'GENPHYS1' => ['General Physics 1', '4.0', self::ACADEMIC_OTHER],
        'GENPHYS2' => ['General Physics 2', '4.0', self::ACADEMIC_OTHER],
        'STEMCAP' => ['Research / Capstone Project', '4.0', self::IMMERSION_RESEARCH],
        // ABM
        'APPECO' => ['Applied Economics', '4.0', self::ACADEMIC_OTHER],
        'BESR' => ['Business Ethics and Social Responsibility', '4.0', self::ACADEMIC_OTHER],
        'FABM1' => ['Fundamentals of Accountancy, Business and Management 1', '4.0', self::ACADEMIC_OTHER],
        'FABM2' => ['Fundamentals of Accountancy, Business and Management 2', '4.0', self::ACADEMIC_OTHER],
        'BUSMATH' => ['Business Mathematics', '4.0', self::ACADEMIC_OTHER],
        'BUSFIN' => ['Business Finance', '4.0', self::ACADEMIC_OTHER],
        'ORGMAN' => ['Organization and Management', '4.0', self::ACADEMIC_OTHER],
        'PRINMARK' => ['Principles of Marketing', '4.0', self::ACADEMIC_OTHER],
        'BES' => ['Business Enterprise Simulation', '4.0', self::IMMERSION_RESEARCH],
        // HUMSS
        'CW' => ['Creative Writing', '4.0', self::ACADEMIC_OTHER],
        'IWRBS' => ['Introduction to World Religions and Belief Systems', '4.0', self::ACADEMIC_OTHER],
        'CNF' => ['Creative Nonfiction', '4.0', self::ACADEMIC_OTHER],
        'TNCT' => ['Trends, Networks and Critical Thinking in the 21st Century', '4.0', self::ACADEMIC_OTHER],
        'PPG' => ['Philippine Politics and Governance', '4.0', self::ACADEMIC_OTHER],
        'CESC' => ['Community Engagement, Solidarity and Citizenship', '4.0', self::ACADEMIC_OTHER],
        'DISS' => ['Disciplines and Ideas in the Social Sciences', '4.0', self::ACADEMIC_OTHER],
        'DIASS' => ['Disciplines and Ideas in the Applied Social Sciences', '4.0', self::ACADEMIC_OTHER],
        'HUMSSCA' => ['HUMSS Culminating Activity', '4.0', self::IMMERSION_RESEARCH],
        // GAS (also takes APPECO, ORGMAN and DRRR above)
        'HUM1' => ['Humanities 1', '4.0', self::ACADEMIC_OTHER],
        'HUM2' => ['Humanities 2', '4.0', self::ACADEMIC_OTHER],
        'SOCSCI1' => ['Social Science 1', '4.0', self::ACADEMIC_OTHER],
        // all strands
        'WORKIMM' => ['Work Immersion', '4.0', self::IMMERSION_RESEARCH],
    ];

    private const SUBJECTS_BY_TYPE = [
        Subject::TYPE_JHS_LEARNING_AREA => self::JHS_LEARNING_AREAS,
        Subject::TYPE_SHS_CORE => self::SHS_CORE_SUBJECTS,
        Subject::TYPE_SHS_APPLIED => self::SHS_APPLIED_SUBJECTS,
        Subject::TYPE_SHS_SPECIALIZED => self::SHS_SPECIALIZED_SUBJECTS,
    ];

    public function run(): void
    {
        foreach (self::SUBJECTS_BY_TYPE as $type => $subjects) {
            foreach ($subjects as $code => [$name, $weeklyHours, $weightGroup]) {
                $this->seedSubject($code, ['name' => $name, 'type' => $type, 'weekly_hours' => $weeklyHours, 'weight_group' => $weightGroup]);
            }
        }
    }

    /** @param array<string, string> $attributes */
    private function seedSubject(string $code, array $attributes): void
    {
        // codes are unique case-insensitively (StoreSubjectRequest), and re-seeding never reverts an admin's edits
        if (Subject::query()->whereRaw('LOWER(code) = LOWER(?)', [$code])->exists()) {
            return;
        }

        Subject::create(['code' => $code, ...$attributes]);
    }
}
