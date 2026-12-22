<?php

declare(strict_types=1);

namespace UbayedTanvir\LaravelTenancy\Tests\Fixtures;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables used by the OR-grouping and pivot tests. Created per test rather
 * than as shared migrations so schema-audit tests keep their fixed schema.
 */
final class TenantPivotSchema
{
    public static function create(): void
    {
        Schema::create('notes', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->tenant();
            $blueprint->string('body')->nullable();
            $blueprint->softDeletes();
            $blueprint->timestamps();
        });

        Schema::create('roles', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('name');
        });

        Schema::create('role_user', function (Blueprint $blueprint): void {
            $blueprint->tenant();
            $blueprint->foreignId('user_id');
            $blueprint->foreignId('role_id');
            $blueprint->string('level')->nullable();
            $blueprint->nullableTimestamps();
        });

        Schema::create('member_roles', function (Blueprint $blueprint): void {
            $blueprint->tenant();
            $blueprint->foreignId('user_id');
            $blueprint->foreignId('role_id');
            $blueprint->string('level')->nullable();
        });

        Schema::create('tags', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('name');
        });

        Schema::create('taggables', function (Blueprint $blueprint): void {
            $blueprint->tenant();
            $blueprint->foreignId('tag_id');
            $blueprint->morphs('taggable');
            $blueprint->string('level')->nullable();
        });

        Schema::create('categories', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->tenant();
            $blueprint->string('code');
            $blueprint->string('parent_code')->nullable();
            $blueprint->string('attachable_type')->nullable();
            $blueprint->string('attachable_code')->nullable();
            $blueprint->integer('amount')->default(0);
            $blueprint->softDeletes();
            $blueprint->timestamps();
        });

        Schema::create('invoices', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->tenant();
            $blueprint->timestamps();
        });

        Schema::create('related_categories', function (Blueprint $blueprint): void {
            $blueprint->string('code');
            $blueprint->string('related_code');
        });
    }
}
