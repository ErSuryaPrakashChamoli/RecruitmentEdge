<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The public marketing website and its CMS (platform-owned, no tenant_id — never any tenant's data):
     * - website_revisions: the whole site (pages, menus, footer, SEO, tracking, …) as one JSON document. One draft (the
     *   working copy), one published (what visitors see), earlier published copies kept as history.
     * - website_posts: blog articles, each with its own draft → published (or scheduled) lifecycle.
     * - website_media: the image library; files live on the public disk under website/.
     * - website_enquiries: "talk to sales" submissions (prospects of the platform operator).
     * - users.website_*: the website team — digital marketing, SEO and content people who sign in only to the Website
     *   studio (/studio) with per-person permissions, no tenant membership and no platform role.
     *
     * Additive only: four new tables and four nullable columns.
     */
    public function up(): void
    {
        Schema::create('website_revisions', function (Blueprint $table): void {
            $table->id();
            $table->string('status', 16)->default('draft');
            $table->longText('content');
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'published_at'], 'website_revisions_status_idx');
        });

        Schema::create('website_posts', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('title', 160);
            $table->string('excerpt', 400)->nullable();
            $table->longText('body')->nullable();
            $table->string('cover', 64)->nullable();
            $table->string('category', 60)->nullable();
            $table->json('tags')->nullable();
            $table->string('author_name', 80)->nullable();
            $table->string('author_role', 80)->nullable();
            $table->string('status', 16)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->boolean('featured')->default(false);
            $table->string('seo_title', 70)->nullable();
            $table->string('seo_description', 170)->nullable();
            $table->boolean('noindex')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'published_at'], 'website_posts_status_idx');
            $table->index('category', 'website_posts_category_idx');
        });

        Schema::create('website_media', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('title', 160);
            $table->string('alt', 250)->nullable();
            $table->string('original_name', 190)->nullable();
            $table->string('mime', 64);
            $table->unsignedInteger('bytes');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('path', 255);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('website_enquiries', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('email', 190);
            $table->string('company', 160)->nullable();
            $table->string('job_title', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('team_size', 32)->nullable();
            $table->string('interest', 64)->nullable();
            $table->text('message')->nullable();
            $table->string('source_path', 190)->nullable();
            $table->json('attribution')->nullable();
            $table->string('status', 16)->default('new');
            $table->string('ip_hash', 64)->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at'], 'website_enquiries_status_idx');
        });

        Schema::table('users', function (Blueprint $table): void {
            // manager | marketing | seo | editor | custom (null: not on the website team)
            $table->string('website_role', 24)->nullable();
            $table->json('website_permissions')->nullable();
            $table->timestamp('website_joined_at')->nullable();
            $table->timestamp('website_suspended_at')->nullable();
        });
    }

    /**
     * Development only: a production rollback is a backup restore (docs/runbooks/failed-migration.md).
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['website_role', 'website_permissions', 'website_joined_at', 'website_suspended_at']);
        });
        Schema::dropIfExists('website_enquiries');
        Schema::dropIfExists('website_media');
        Schema::dropIfExists('website_posts');
        Schema::dropIfExists('website_revisions');
    }
};
