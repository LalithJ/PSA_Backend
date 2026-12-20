<?php

namespace App\Services;

use App\Models\Person;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

/**
 * Builds the deliberate AI context (and the personalization snapshot) for a
 * contact. The whole raw contact model is never sent to the AI — only the
 * information explicitly selected/recommended is included.
 *
 * Adaptations to the existing schema (see agent.md §9/§10/§24):
 *  - people.email holds either a single email string or a JSON array string;
 *    we decode it to an array for the email selector.
 *  - skills live as a JSON array of strings on people (not a separate entity),
 *    so selected skills are skill strings (not IDs).
 *  - experience / education rows use UUID ids and belong to a person via
 *    person_id; we validate supplied ids against the contact.
 */
class ContactMessageContextBuilder
{
    /**
     * Decode a contact's email column into a normalized list of addresses.
     * Tolerates a single plain string OR a JSON array string AND plain arrays.
     *
     * @return string[]
     */
    public function emailsFor(Person $person): array
    {
        $raw = $person->email;

        if ($raw === null || $raw === '') {
            return [];
        }

        $decoded = $raw;

        if (is_string($raw)) {
            $trimmed = trim($raw);
            // JSON array string like '["a@b.com","c@d.com"]'
            if (Str::startsWith($trimmed, '[')) {
                $candidate = json_decode($trimmed, true);
                $decoded = is_array($candidate) ? $candidate : [$trimmed];
            } else {
                $decoded = [$trimmed];
            }
        }

        if (!is_array($decoded)) {
            $decoded = [$decoded];
        }

        $emails = array_values(array_filter(array_map(
            fn ($e) => is_string($e) ? trim($e) : '',
            $decoded
        )));

        return array_values(array_unique($emails));
    }

    /**
     * Whether the given email belongs to the contact (server-side validation so
     * a user cannot target an arbitrary/another-contact email).
     */
    public function emailBelongsToContact(Person $person, ?string $email): bool
    {
        if ($email === null || $email === '') {
            return false;
        }

        return in_array($email, $this->emailsFor($person), true);
    }

    /**
     * The personalization data surfaced to the composer UI for this contact.
     */
    public function personalizationOptionsFor(Person $person): array
    {
        $experiences = $person->experiences?->map(fn ($e) => [
            'id' => $e->id,
            'company' => $e->company,
            'position' => $e->position,
            'start_date' => optional($e->start_date)->toDateString(),
            'end_date' => optional($e->end_date)?->toDateString(),
            'current' => (bool) $e->current,
            'description' => $e->description,
        ])->values() ?? [];

        $education = $person->education?->map(fn ($e) => [
            'id' => $e->id,
            'institution' => $e->institution,
            'degree' => $e->degree,
            'field' => $e->field,
            'start_date' => optional($e->start_date)->toDateString(),
            'end_date' => optional($e->end_date)?->toDateString(),
        ])->values() ?? [];

        return [
            'current_position' => [
                'position' => $person->position,
                'company' => $person->company,
                'available' => filled($person->position),
            ],
            'employment_history' => $experiences,
            'education' => $education,
            'skills' => is_array($person->skills) ? array_values($person->skills) : [],
            'location' => $person->location,
        ];
    }

    /**
     * Validate the selected context input and build the AI context snapshot.
     *
     * @param  Person  $person
     * @param  string  $mode   'recommended' | 'manual'
     * @param  array   $context {
     *     current_position?: bool,
     *     experience_ids?: string[],
     *     education_ids?: string[],
     *     skills?: string[],
     * }
     * @return array The personalization snapshot (safe to persist + feed the AI).
     *
     * @throws ValidationException When any selected item does not belong to the contact.
     */
    public function buildContext(Person $person, string $mode, array $context): array
    {
        $options = $this->personalizationOptionsFor($person);

        $currentPosition = !empty($context['current_position']) && $options['current_position']['available'];

        // Validate + resolve employment records
        $experienceIds = array_values(array_filter((array) ($context['experience_ids'] ?? [])));
        $selectedExperiences = [];
        if ($experienceIds !== []) {
            $owned = $person->experiences()->whereIn('id', $experienceIds)->get()->keyBy('id');
            foreach ($experienceIds as $id) {
                if (!$owned->has((string) $id)) {
                    throw ValidationException::withMessages([
                        'context.experience_ids' => "Employment record {$id} does not belong to this contact.",
                    ]);
                }
                $selectedExperiences[] = (string) $id;
            }
        }

        // Validate + resolve education records
        $educationIds = array_values(array_filter((array) ($context['education_ids'] ?? [])));
        $selectedEducation = [];
        if ($educationIds !== []) {
            $owned = $person->education()->whereIn('id', $educationIds)->get()->keyBy('id');
            foreach ($educationIds as $id) {
                if (!$owned->has((string) $id)) {
                    throw ValidationException::withMessages([
                        'context.education_ids' => "Education record {$id} does not belong to this contact.",
                    ]);
                }
                $selectedEducation[] = (string) $id;
            }
        }

        // Validate + resolve skills (strings)
        $skillPool = $options['skills'];
        $requestedSkills = array_values(array_filter((array) ($context['skills'] ?? [])));
        foreach ($requestedSkills as $skill) {
            if (!in_array($skill, $skillPool, true)) {
                throw ValidationException::withMessages([
                    'context.skills' => "Skill \"{$skill}\" is not in this contact's profile.",
                ]);
            }
        }
        $selectedSkills = $requestedSkills;

        return [
            'mode' => $mode,
            'name' => trim(($person->first_name ?? '') . ' ' . ($person->last_name ?? '')),
            'current_position' => $currentPosition
                ? ['position' => $person->position, 'company' => $person->company]
                : null,
            'profile_position' => $person->position,
            'profile_company' => $person->company,
            'location' => $person->location,
            'employment_history' => $selectedExperiences,
            'education' => $selectedEducation,
            'skills' => $selectedSkills,
        ];
    }
}
