<?php

// @formatter:off
// phpcs:ignoreFile
/**
 * A helper file for your Eloquent Models
 * Copy the phpDocs from this file to the correct Model,
 * And remove them from this file, to prevent double declarations.
 *
 * @author Barry vd. Heuvel <barryvdh@gmail.com>
 */


namespace App\Models{
/**
 * @property string $id
 * @property int $user_id
 * @property string $person_id
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Person $person
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Connection newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Connection newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Connection query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Connection whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Connection whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Connection wherePersonId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Connection whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Connection whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Connection whereUserId($value)
 */
	class Connection extends \Eloquent {}
}

namespace App\Models{
/**
 * @property string $id
 * @property string $person_id
 * @property string $institution
 * @property string $degree
 * @property string $field
 * @property \Illuminate\Support\Carbon $start_date
 * @property \Illuminate\Support\Carbon|null $end_date
 * @property numeric|null $gpa
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Person $person
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education whereDegree($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education whereEndDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education whereField($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education whereGpa($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education whereInstitution($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education wherePersonId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education whereStartDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Education whereUpdatedAt($value)
 */
	class Education extends \Eloquent {}
}

namespace App\Models{
/**
 * @property string $id
 * @property string $person_id
 * @property string $company
 * @property string $position
 * @property \Illuminate\Support\Carbon $start_date
 * @property \Illuminate\Support\Carbon|null $end_date
 * @property string|null $description
 * @property bool $current
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Person $person
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience whereCompany($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience whereCurrent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience whereEndDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience wherePersonId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience wherePosition($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience whereStartDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Experience whereUpdatedAt($value)
 */
	class Experience extends \Eloquent {}
}

namespace App\Models{
/**
 * @property string $id
 * @property int $user_id
 * @property string|null $search_id
 * @property string $format
 * @property string $status
 * @property string|null $download_url
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\SearchHistory|null $search
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest whereCompletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest whereDownloadUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest whereFormat($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest whereSearchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ExportRequest whereUserId($value)
 */
	class ExportRequest extends \Eloquent {}
}

namespace App\Models{
/**
 * @property string $id
 * @property string $first_name
 * @property string $last_name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $company
 * @property string|null $position
 * @property string|null $location
 * @property string|null $linkedin_url
 * @property string|null $avatar_url
 * @property string|null $bio
 * @property array<array-key, mixed>|null $skills
 * @property \Illuminate\Support\Carbon $last_updated
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Connection> $connections
 * @property-read int|null $connections_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Education> $education
 * @property-read int|null $education_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Experience> $experiences
 * @property-read int|null $experiences_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\RevealedContact> $revealedBy
 * @property-read int|null $revealed_by_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\SocialProfile> $socialProfiles
 * @property-read int|null $social_profiles_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereAvatarUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereBio($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereCompany($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereFirstName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereLastName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereLastUpdated($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereLinkedinUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereLocation($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person wherePhone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person wherePosition($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereSkills($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Person whereUpdatedAt($value)
 */
	class Person extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property int $user_id
 * @property string $person_id
 * @property string $type
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Person|null $person
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RevealedContact newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RevealedContact newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RevealedContact query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RevealedContact whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RevealedContact whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RevealedContact wherePersonId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RevealedContact whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RevealedContact whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RevealedContact whereUserId($value)
 */
	class RevealedContact extends \Eloquent {}
}

namespace App\Models{
/**
 * @property string $id
 * @property int $user_id
 * @property string|null $query
 * @property array<array-key, mixed>|null $filters
 * @property int $results_count
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\ExportRequest> $exportRequests
 * @property-read int|null $export_requests_count
 * @property-read \App\Models\User $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory whereFilters($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory whereQuery($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory whereResultsCount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SearchHistory whereUserId($value)
 */
	class SearchHistory extends \Eloquent {}
}

namespace App\Models{
/**
 * @property string $id
 * @property string $person_id
 * @property string $platform
 * @property string $url
 * @property string|null $username
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Person $person
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile wherePersonId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile wherePlatform($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile whereUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SocialProfile whereUsername($value)
 */
	class SocialProfile extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $remember_token
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int $credits
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Connection> $connections
 * @property-read int|null $connections_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\ExportRequest> $exportRequests
 * @property-read int|null $export_requests_count
 * @property-read \App\Models\UserProfile|null $profile
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\RevealedContact> $revealedContacts
 * @property-read int|null $revealed_contacts_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\SearchHistory> $searchHistory
 * @property-read int|null $search_history_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \Laravel\Sanctum\PersonalAccessToken> $tokens
 * @property-read int|null $tokens_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereCredits($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmailVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRememberToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUpdatedAt($value)
 */
	class User extends \Eloquent {}
}

namespace App\Models{
/**
 * @property string $id
 * @property string $email
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string|null $avatar_url
 * @property string|null $bio
 * @property string|null $phone
 * @property string|null $location
 * @property string $role
 * @property string $subscription_plan
 * @property \Illuminate\Support\Carbon|null $subscription_expires_at
 * @property \Illuminate\Support\Carbon|null $last_login_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int|null $user_id
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereAvatarUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereBio($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereFirstName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereLastLoginAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereLastName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereLocation($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile wherePhone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereRole($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereSubscriptionExpiresAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereSubscriptionPlan($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|UserProfile whereUserId($value)
 */
	class UserProfile extends \Eloquent {}
}

