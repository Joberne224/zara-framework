<?php

declare(strict_types=1);

namespace Zara\Core\Media\Migrations;

use Zara\Database\DatabaseInterface;
use Zara\Database\Migrations\Migration;
use Zara\Database\Schema\Blueprint;
use Zara\Database\Schema\Schema;

final class CreateMediaAssetsTable extends Migration
{
    public function up(DatabaseInterface $db, Schema $schema): void
    {
        $schema->create('media_assets', static function (Blueprint $table): void {
            $table->id();
            $table->string('owner_id', 191);
            $table->string('path', 1024);
            $table->string('original_name', 255);
            $table->string('mime_type', 127);
            $table->bigInteger('size')->unsigned();
            $table->string('sha256', 64);
            $table->integer('width')->nullable();
            $table->integer('height')->nullable();
            $table->string('thumbnail_path', 1024)->nullable();
            $table->dateTime('created_at');
            $table->index('owner_id');
            $table->index('sha256');
        });
    }

    public function down(DatabaseInterface $db, Schema $schema): void
    {
        $schema->drop('media_assets');
    }
}
