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

        // Required NOT NULL columns: a record without a first + last name
        // cannot be stored, so it is skipped instead of aborting the batch.
        if (trim((string) ($people['first_name'] ?? '')) === '' || trim((string) ($people['last_name'] ?? '')) === '') {
            return false;
        }

        if (! $this->upsertPerson($people)) {
            return false;
        }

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
     *
     * Each record runs in its own savepoint so one bad record (constraint
     * error, ...) cannot abort the rest of the batch. The count includes records
     * whose person already exists (matched by id or linkedin_url): a batch of
     * already-known people is NOT "no results".
     *
     * @return int  number of records whose person is present (imported or existing)
     */
    public function importResults(array $records): int
    {
        $count = 0;

        foreach ($records as $record) {
            $payload = $record['promoted_data'] ?? null;
            if (! is_array($payload)) {
                continue;
            }

            try {
                // Nested transaction -> SAVEPOINT: per-record isolation.
                if (DB::transaction(fn () => $this->importPayload($payload))) {
                    $count++;
                }
            } catch (\Throwable $e) {
                // One bad record must not wedge the job or lose the good ones.
                report($e);
            }
        }

        return $count;
    }

    private function upsertPerson(array $row): bool
    {
        $id = $row['id'] ?? (string) \Illuminate\Support\Str::uuid();
        $data = $this->onlyExistingColumns(Person::class, $row);

        // Resolve an existing person by linkedin_url (UNIQUE) before inserting:
        // a different id for the same profile would violate the index, so the
        // record is skipped (no duplicate, no clobbering of the existing row) but
        // counts as PRESENT - the person is in the DB, so the batch is not empty.
        $linkedin = isset($data['linkedin_url']) ? trim((string) $data['linkedin_url']) : '';
        if ($linkedin !== '') {
            $existingByUrl = Person::query()->where('linkedin_url', $linkedin)->first();
            if ($existingByUrl && (string) $existingByUrl->id !== (string) $id) {
                return true;
            }
        }

        $existing = Person::query()->find($id);

        if ($existing) {
            // Never overwrite a known contact value with null/empty.
            foreach (['email', 'phone'] as $key) {
                if (array_key_exists($key, $data)
                    && ($data[$key] === null || $data[$key] === '')
                    && $existing->{$key} !== null && $existing->{$key} !== '') {
                    unset($data[$key]);
                }
            }
        }

        // id is the PK / natural key; fill/update against it.
        Person::query()->updateOrCreate(
            ['id' => $id],
            $data
        );

        return true;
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
