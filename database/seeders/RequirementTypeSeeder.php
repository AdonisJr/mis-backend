<?php

namespace Database\Seeders;

use App\Models\RequirementType;
use Illuminate\Database\Seeder;

class RequirementTypeSeeder extends Seeder
{
    private const NAME = 'name';

    private const APPLIES_TO = 'applies_to';

    private const IS_REQUIRED = 'is_required';

    private const IS_ACTIVE = 'is_active';

    private const DISPLAY_ORDER = 'display_order';

    private const DESCRIPTION = 'description';

    private const ECCD_NOTE = 'For Kindergarten learners. Activate once a Kindergarten grade level exists.';

    // keyed on code; no grade levels are stored, so every default applies at every level
    private const DEFAULT_TYPES = [
        'PSA' => [self::NAME => 'PSA Birth Certificate', self::APPLIES_TO => RequirementType::APPLIES_TO_ALL, self::IS_REQUIRED => true, self::IS_ACTIVE => true, self::DISPLAY_ORDER => 1, self::DESCRIPTION => null],
        'F138' => [self::NAME => 'Form 138 / SF9 Report Card', self::APPLIES_TO => RequirementType::APPLIES_TO_ALL, self::IS_REQUIRED => true, self::IS_ACTIVE => true, self::DISPLAY_ORDER => 2, self::DESCRIPTION => null],
        'F137' => [self::NAME => 'Form 137 / SF10', self::APPLIES_TO => RequirementType::APPLIES_TO_TRANSFEREE, self::IS_REQUIRED => true, self::IS_ACTIVE => true, self::DISPLAY_ORDER => 3, self::DESCRIPTION => null],
        'ECCD' => [self::NAME => 'ECCD Checklist', self::APPLIES_TO => RequirementType::APPLIES_TO_ALL, self::IS_REQUIRED => true, self::IS_ACTIVE => false, self::DISPLAY_ORDER => 4, self::DESCRIPTION => self::ECCD_NOTE],
        'GMC' => [self::NAME => 'Certificate of Good Moral Character', self::APPLIES_TO => RequirementType::APPLIES_TO_TRANSFEREE, self::IS_REQUIRED => false, self::IS_ACTIVE => true, self::DISPLAY_ORDER => 5, self::DESCRIPTION => null],
        'PHOTO' => [self::NAME => '2x2 ID Photo', self::APPLIES_TO => RequirementType::APPLIES_TO_ALL, self::IS_REQUIRED => false, self::IS_ACTIVE => true, self::DISPLAY_ORDER => 6, self::DESCRIPTION => null],
    ];

    /**
     * Seed the default enrollment requirement types.
     */
    public function run(): void
    {
        // keyed on code and never overwriting, so re-seeding neither duplicates a type nor reverts an admin's edits
        foreach (self::DEFAULT_TYPES as $typeCode => $typeAttributes) {
            $this->seedType($typeCode, $typeAttributes);
        }
    }

    /**
     * @param  array<string, mixed>  $typeAttributes
     */
    private function seedType(string $typeCode, array $typeAttributes): void
    {
        $isNameTakenByOtherCode = RequirementType::withSameName($typeAttributes[self::NAME])->where('code', '!=', $typeCode)->exists();

        // an admin may already own the name under another code; creating the default would break the unique-name rule
        if ($isNameTakenByOtherCode) {
            return;
        }

        $requirementType = RequirementType::firstOrCreate(['code' => $typeCode], [
            self::NAME => $typeAttributes[self::NAME],
            self::APPLIES_TO => $typeAttributes[self::APPLIES_TO],
            self::IS_REQUIRED => $typeAttributes[self::IS_REQUIRED],
            self::DISPLAY_ORDER => $typeAttributes[self::DISPLAY_ORDER],
            self::DESCRIPTION => $typeAttributes[self::DESCRIPTION],
        ]);

        if ($requirementType->wasRecentlyCreated && ! $typeAttributes[self::IS_ACTIVE]) {
            $requirementType->forceFill([self::IS_ACTIVE => false])->save();
        }
    }
}
