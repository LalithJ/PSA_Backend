<?php

namespace App\Services;

use App\Models\Certification;
use App\Models\Education;
use App\Models\Experience;
use App\Models\HonorAward;
use App\Models\Language;
use App\Models\Person;
use App\Models\Project;
use App\Models\Publication;
use App\Models\Recommendation;
use App\Models\SocialProfile;
use App\Models\VolunteerExperience;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Pure structured copier/upserter of a scraper `promoted_data` record into the
 * existing people domain (L4 importer).
 *
 * HARD RULE: this service NEVER alters the `people` schema or its related tables
 * (no DDL, no new columns). It only fills EXISTING columns, and it: 
 *   - tolerates/ignores any promoted_data field that has no target column
 *     (so future promoter additions never force a people-schema change), and
 *   - is idempotent (keyed by the deterministic ids the promoter already emits,
 *     so re-import after a crash never duplicates).
 * It does NOT reimplement source-position / company-title / deterministic-id /
 * rich-field logic — that is the promoter's output, copied verbatim here.
 */
class PromotedDataImporter
{
    /**
     * Map a promoted_data table key -> Eloquent model class.
     * Only tables that map to existing people-domain columns are handled;
     * anything not listed (or not present in the payload) is ignored/tolerated.
     */
    private const TABLE_MODELS = [
        'experience' => Experience::class,
        'education' => Education::class,
        'social_profiles' => SocialProfile::class,
        'languages' => Language::class,
        'certifications' => Certification::class,
        'projects' => Project::class,
        'publications' => Publication::class,
        'volunteer_experience' => VolunteerExperience::class,
        'honors_and_awards' => HonorAward::class,
        'recommendations' => Recommendation::class,
    ];

    /**
     * Import one promoted_data payload (single person + its children).
     *
     * @param array $payload a `/results` record's `promoted_data`
     * @return bool  true when at least one person row was upserted
     */
    public function importPayload(array $payload): bool
    {
        $people = $payload['people'] ?? null;

        if (! is_array($people)) {
            return false;
        }

        $this->upsertPerson($people);

        foreach (static::TABLE_MODELS as $key => $model) {
            $rows = $payload[$key] ?? [];
            if (! is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $this->upsertChild($model, $row);
                }
            }
        }

        return true;
    }

    /**
     * Import a full /results array (list of records, each with promoted_data).
     * @return int  number of people successfully imported
     */
    public function importResults(array $records): int
    {
        $count = 0;
        DB::transaction(function () use ($records, &$count) {
            foreach ($records as $record) {
                $payload = $record['promoted_data'] ?? null;
                if (is_array($payload) && $this->importPayload($payload)) {
                    $count++;
                }
            }
        });
        return $count;
    }

    private function upsertPerson(array $row): void
    {
        $id = $row['id'] ?? (string) \Illuminate\Support\Str::uuid();
        $data = $this->onlyExistingColumns(Person::class, $row);
        // id is the PK / natural key; fill/update against it.
        Person::query()->updateOrCreate(
            ['id' => $id],
            $data
        );
    }

    private function upsertChild(string $model, array $row): void
    {
        if (empty($row['id']) || empty($row['person_id'])) {
            return; // a child row without id/person linkage cannot be placed
        }
        $data = $this->onlyExistingColumns($model, $row);
        /** @var Model $model */
        $model::query()->updateOrCreate(
            ['id' => $row['id'], 'person_id' => $row['person_id']],
            $data
        );
    }

    /**
     * Keep only keys that map to fillable/existing columns of the model so any
     * unknown promoted_data field added by a future promoter is tolerated.
     */
    private function onlyExistingColumns(string $model, array $row): array
    {
        /** @var Model $model */
        $fillable = (new $model())->getFillable();
        $data = array_intersect_key($row, array_flip($fillable));
        return $this->nullInvalidDates($model, $data);
    }

    /**
     * Date-robustness (2026-09-10). Any value for a date-ish column that is not
     * a real, parseable date is coerced to NULL. A legacy/edge literal like
     * "Present-01" in stored promoted_data would otherwise hard-fail the
     * Eloquent `date` cast (Carbon parse error) and abort the whole import. We
     * never fabricate; NULL is the safe representation. Non-date columns and
     * already-NULL/empty date values pass through unchanged.
     */
    private function nullInvalidDates(string $model, array $data): array
    {
        $casts = (new $model())->getCasts();

        foreach ($data as $key => $value) {
            $cast = $casts[$key] ?? null;
            $isDateCol = in_array($cast, ['date', 'datetime', 'immutable_date', 'immutable_datetime'], true);
            if (! $isDateCol || $value === null || $value === '') {
                continue;
            }
            // Normalize a YYYY or YYYY-MM to a parseable YYYY-MM-DD for Carbon.
            $s = trim((string) $value);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
                continue; // valid date, keep
            }
            if (preg_match('/^\d{4}-\d{2}$/', $s)) {
                $data[$key] = $s . '-01';
                continue;
            }
            if (preg_match('/^\d{4}$/', $s)) {
                $data[$key] = $s . '-01-01';
                continue;
            }
            // not a clean date (e.g. "Present", unparseable) -> NULL, never crash
            $data[$key] = null;
        }
        return $data;
    }
}
