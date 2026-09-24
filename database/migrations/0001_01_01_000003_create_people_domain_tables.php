<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {

        Schema::create('people', function (Blueprint $table) {
            $table->string('id');
            $table->string('first_name');
            $table->string('last_name');
            $table->text('email')->nullable();
            $table->string('phone')->nullable();
            $table->string('company')->nullable();
            $table->string('position')->nullable();
            $table->string('location')->nullable();
            $table->string('linkedin_url')->nullable();
            $table->string('avatar_url')->nullable();
            $table->text('bio')->nullable();
            $table->json('skills')->nullable();
            $table->string('country_code', 8)->nullable();
            $table->integer('connections')->nullable();
            $table->integer('followers')->nullable();
            $table->boolean('influencer')->default(false);
            $table->timestamp('last_updated')->useCurrent();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["company"], 'people_company_index');
            $table->index(["first_name","last_name"], 'people_first_name_last_name_index');
            $table->unique(["linkedin_url"], 'people_linkedin_url_unique');
            $table->index(["location"], 'people_location_index');
            $table->index(["position"], 'people_position_index');
        });

        Schema::create('education', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->string('institution');
            $table->string('degree')->nullable();
            $table->string('field')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->decimal('gpa', 3, 2)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'education_person_id_index');
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
        });

        Schema::create('experience', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->string('company');
            $table->string('position')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->text('description')->nullable();
            $table->boolean('current')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'experience_person_id_index');
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
        });

        Schema::create('social_profiles', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->string('platform');
            $table->string('url');
            $table->string('username')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'social_profiles_person_id_index');
            $table->index(["platform"], 'social_profiles_platform_index');
            $table->foreign('person_id')->references('id')->on('people')->cascadeOnDelete();
        });


        Schema::create('languages', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->string('language', 100)->nullable();
            $table->string('proficiency', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'languages_person_id_index');
        });

        Schema::create('certifications', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->string('title', 255)->nullable();
            $table->string('issuer', 255)->nullable();
            $table->string('meta', 255)->nullable();
            $table->string('credential_id', 255)->nullable();
            $table->string('credential_url', 500)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'certifications_person_id_index');
        });

        Schema::create('projects', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->string('title', 255)->nullable();
            $table->string('start_date', 50)->nullable();
            $table->text('description')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'projects_person_id_index');
        });

        Schema::create('publications', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->string('title', 500)->nullable();
            $table->string('subtitle', 500)->nullable();
            $table->string('date', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'publications_person_id_index');
        });

        Schema::create('volunteer_experience', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->string('title', 255)->nullable();
            $table->string('organization', 255)->nullable();
            $table->string('cause', 255)->nullable();
            $table->text('info')->nullable();
            $table->string('duration', 255)->nullable();
            $table->string('start_date', 50)->nullable();
            $table->string('end_date', 50)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'volunteer_experience_person_id_index');
        });

        Schema::create('honors_and_awards', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->string('title', 255)->nullable();
            $table->string('date', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('publication', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'honors_and_awards_person_id_index');
        });

        Schema::create('recommendations', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('person_id');
            $table->text('text_')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->primary('id');
            $table->index(["person_id"], 'recommendations_person_id_index');
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('recommendations');
        Schema::dropIfExists('honors_and_awards');
        Schema::dropIfExists('volunteer_experience');
        Schema::dropIfExists('publications');
        Schema::dropIfExists('projects');
        Schema::dropIfExists('certifications');
        Schema::dropIfExists('languages');
        Schema::dropIfExists('social_profiles');
        Schema::dropIfExists('experience');
        Schema::dropIfExists('education');
        Schema::dropIfExists('people');
    }
};
