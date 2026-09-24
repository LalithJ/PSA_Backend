<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {

        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('slug');
            $table->string('code')->nullable();
            $table->string('name');
            $table->integer('reveal_monthly_credits');
            $table->integer('monthly_search_limit');
            $table->unsignedInteger('daily_search_limit')->default(0);
            $table->unsignedInteger('max_results_per_query')->default(30);
            $table->unsignedInteger('ai_gen_limit')->default(0);
            $table->decimal('price', 8, 2);
            $table->decimal('annual_price', 8, 2)->default(0.00);
            $table->string('currency', 3)->default('USD');
            $table->string('stripe_monthly_price_id')->nullable();
            $table->string('stripe_annual_price_id')->nullable();
            $table->string('stripe_product_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('payment_gateway_required')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(["slug"], 'subscription_plans_slug_unique');
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email');
            $table->integer('reveal_monthly_credits')->default(0);
            $table->integer('reveal_topup_credits')->default(0);
            $table->unsignedInteger('ai_gen_monthly_credits')->default(0);
            $table->unsignedInteger('ai_gen_topup_credits')->default(0);
            $table->timestamp('ai_gen_last_reset_at')->nullable();
            $table->timestamp('subscription_expires_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('remember_token', 100)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('last_credit_reset_at')->nullable();
            $table->unsignedBigInteger('subscription_plan_id');
            $table->string('stripe_id')->nullable();
            $table->string('pm_type')->nullable();
            $table->string('pm_last_four', 4)->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->unique(["email"], 'users_email_unique');
            $table->index(["stripe_id"], 'users_stripe_id_index');
            $table->foreign('subscription_plan_id')->references('id')->on('subscription_plans')->cascadeOnDelete();
        });

        Schema::create('user_profiles', function (Blueprint $table) {
            $table->char('id', 36);
            $table->string('avatar_url')->nullable();
            $table->text('bio')->nullable();
            $table->string('phone')->nullable();
            $table->string('location')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->primary('id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('type');
            $table->string('stripe_id');
            $table->string('stripe_status');
            $table->string('stripe_price')->nullable();
            $table->integer('quantity')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(["stripe_id"], 'subscriptions_stripe_id_unique');
            $table->index(["user_id","stripe_status"], 'subscriptions_user_id_stripe_status_index');
        });

        Schema::create('subscription_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('subscription_id');
            $table->string('stripe_id');
            $table->string('stripe_product');
            $table->string('stripe_price');
            $table->string('meter_id')->nullable();
            $table->integer('quantity')->nullable();
            $table->string('meter_event_name')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(["stripe_id"], 'subscription_items_stripe_id_unique');
            $table->index(["subscription_id","stripe_price"], 'subscription_items_subscription_id_stripe_price_index');
        });

        Schema::create('topup_packages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('credits');
            $table->string('wallet')->default('reveal');
            $table->boolean('payment_gateway_required')->default(false);
            $table->decimal('price', 8, 2);
            $table->string('stripe_price_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('topup_packages');
        Schema::dropIfExists('subscription_items');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('user_profiles');
        Schema::dropIfExists('users');
        Schema::dropIfExists('subscription_plans');
    }
};
