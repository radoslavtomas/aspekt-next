<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('navigations', function (Blueprint $t): void {
            $this->base($t);
            $t->string('section_key')->unique();
            foreach (['name_sk', 'name_en', 'component', 'route'] as $column) {
                $t->string($column);
            }
            $t->integer('position');
        });
        Schema::create('pages', function (Blueprint $t): void {
            $this->base($t);
            $t->string('page_key')->nullable()->unique();
            $t->string('name_sk');
            $t->string('name_en')->nullable();
            $t->longText('body_sk');
            $t->longText('body_en')->nullable();
        });
        foreach (['files', 'downloads'] as $name) {
            Schema::create($name, function (Blueprint $t): void {
                $this->base($t);
                foreach (['filename', 'filepath', 'filemime'] as $column) {
                    $t->string($column);
                }
                $t->bigInteger('filesize');
            });
            $this->checks($name, ['filesize >= 0']);
        }
        Schema::create('settings', function (Blueprint $t): void {
            $this->base($t);
            $t->string('key')->unique();
            $t->text('value');
            $t->boolean('active')->default(true);
        });
        Schema::create('translations', function (Blueprint $t): void {
            $this->base($t);
            $t->string('key')->unique();
            $t->text('sk');
            $t->text('en');
            $t->boolean('active')->default(true);
        });
        Schema::create('order_statuses', function (Blueprint $t): void {
            $this->base($t);
            $t->string('status')->unique();
            $t->string('description');
        });
        Schema::create('order_countries', function (Blueprint $t): void {
            $this->base($t);
            $t->string('country_name_sk');
            $t->string('country_name_en');
            $t->string('country_iso_code_2')->unique();
            $t->string('country_iso_code_3')->unique();
        });
        Schema::create('books', function (Blueprint $t): void {
            $this->content($t);
            foreach (['editors', 'translation', 'cover', 'isbn'] as $column) {
                $t->string($column)->nullable();
            }
            $t->text('sample')->nullable();
            $t->boolean('is_product')->default(false);
            $t->boolean('is_ebook')->default(false);
            $t->json('eshop_links')->nullable();
            $t->bigInteger('aspekt_price')->nullable();
            $t->bigInteger('common_price')->nullable();
            $t->integer('pages')->nullable();
            $t->dateTime('published_at')->nullable();
        });
        $this->checks('books', ['aspekt_price IS NULL OR aspekt_price >= 0', 'common_price IS NULL OR common_price >= 0', 'pages IS NULL OR pages > 0']);
        Schema::create('blogs', function (Blueprint $t): void {
            $this->content($t, false);
            $t->foreignId('blog_type_id')->constrained('navigations')->restrictOnDelete();
            $t->string('authors_cite')->nullable();
            $t->string('feature_img')->nullable();
            $t->dateTime('publish_at')->nullable();
        });
        Schema::create('events', function (Blueprint $t): void {
            $this->content($t, false, false);
            $t->string('feature_img')->nullable();
            $t->date('date_start')->nullable();
            $t->date('date_end')->nullable();
            $t->time('time_start')->nullable();
            $t->time('time_end')->nullable();
            $t->string('place')->nullable();
        });
        Schema::create('people', function (Blueprint $t): void {
            $this->base($t);
            $this->author($t);
            $t->integer('type_id');
            $t->string('title');
            $t->string('slug')->nullable()->index();
            $t->text('teaser');
            $t->text('body');
            $t->text('links')->nullable();
            $t->string('avatar')->nullable();
            $t->boolean('published');
            $t->string('language')->default('sk');
        });
        Schema::create('categories', function (Blueprint $t): void {
            $this->base($t);
            $t->foreignId('page_id')->nullable()->constrained('pages')->restrictOnDelete();
            $t->foreignId('navigation_id')->constrained('navigations')->restrictOnDelete();
            $t->boolean('is_dynamic');
            $t->string('name_sk');
            $t->string('name_en');
            $t->string('url');
            $t->boolean('active')->default(true);
            $t->integer('position');
            $t->unique(['navigation_id', 'url']);
            $t->index(['navigation_id', 'position', 'id']);
        });
        foreach (['book', 'blog'] as $owner) {
            foreach (['category' => 'categories', 'file' => 'files', 'download' => 'downloads'] as $related => $parent) {
                Schema::create($owner.'_'.$related, function (Blueprint $t) use ($owner, $related, $parent): void {
                    $this->base($t);
                    $t->foreignId($owner.'_id')->constrained($owner.'s')->cascadeOnDelete();
                    $t->foreignId($related.'_id')->constrained($parent)->restrictOnDelete();
                    $t->unique([$owner.'_id', $related.'_id']);
                    $t->index([$related.'_id', $owner.'_id']);
                });
            }
        }
        Schema::create('orders', function (Blueprint $t): void {
            $this->base($t);
            $t->string('order_status_id');
            $t->foreign('order_status_id')->references('status')->on('order_statuses')->restrictOnDelete();
            $t->bigInteger('order_total');
            $t->bigInteger('postage')->nullable();
            $t->integer('product_count');
            $t->string('primary_email')->default('');
            foreach (['delivery', 'billing'] as $prefix) {
                foreach (['first_name', 'last_name', 'phone', 'company', 'street1', 'street2', 'city', 'postal_code'] as $field) {
                    $column = $t->string($prefix.'_'.$field);
                    if ($prefix === 'billing' || in_array($field, ['phone', 'company', 'street2'], true)) {
                        $column->nullable();
                    } else {
                        $column->default('');
                    }
                }
                $t->foreignId($prefix.'_country')->default(703)->constrained('order_countries')->restrictOnDelete();
            }
            $t->string('payment_method')->nullable();
            $t->string('currency')->default('EUR');
            $t->string('host')->nullable();
            $t->index(['order_status_id', 'created_at', 'id']);
        });
        $this->checks('orders', ['order_total >= 0', 'postage IS NULL OR postage >= 0', 'product_count >= 0']);
        Schema::create('order_items', function (Blueprint $t): void {
            $this->base($t);
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->foreignId('book_id')->nullable()->constrained('books')->nullOnDelete();
            $t->unsignedBigInteger('legacy_book_id')->nullable();
            $t->bigInteger('price');
            $t->string('title');
            $t->integer('qty');
        });
        $this->checks('order_items', ['price >= 0', 'qty > 0']);
        Schema::create('order_comments', function (Blueprint $t): void {
            $this->base($t);
            $t->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $t->text('comment');
            $t->index(['order_id', 'created_at', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['order_comments', 'order_items', 'orders', 'blog_download', 'blog_file', 'blog_category', 'book_download', 'book_file', 'book_category', 'categories', 'people', 'events', 'blogs', 'books', 'order_countries', 'order_statuses', 'translations', 'settings', 'downloads', 'files', 'pages', 'navigations'] as $name) {
            Schema::dropIfExists($name);
        }
    }

    private function base(Blueprint $t): void
    {
        $t->charset = 'utf8mb4';
        $t->collation = 'utf8mb4_unicode_ci';
        $t->id();
        $t->timestamps();
    }

    private function author(Blueprint $t): void
    {
        $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
        $t->bigInteger('legacy_user_id')->nullable();
    }

    private function content(Blueprint $t, bool $nullableBody = true, bool $authors = true): void
    {
        $this->base($t);
        $this->author($t);
        $t->string('title');
        $t->string('slug')->nullable()->index();
        $t->string('subtitle')->nullable();
        if ($authors) {
            $t->string('authors')->nullable();
        }
        $t->text('teaser')->nullable();
        $body = $t->longText('body');
        if ($nullableBody) {
            $body->nullable();
        }
        $t->text('links')->nullable();
        $t->boolean('featured')->default(false);
        $home = $t->boolean('home_page')->nullable();
        if ($t->getTable() !== 'events') {
            $home->default(false);
        }
        $t->boolean('published')->default(false);
        $t->string('language')->default('sk');
    }

    /** @param list<string> $expressions */
    private function checks(string $table, array $expressions): void
    {
        foreach ($expressions as $i => $expression) {
            if (DB::getDriverName() === 'sqlite') {
                // SQLite cannot ALTER ADD CHECK; equivalent triggers cover direct SQL writes too.
                foreach (['INSERT', 'UPDATE'] as $event) {
                    $qualified = preg_replace_callback('/\b[a-z_]+\b/i', fn ($m) => in_array(strtoupper($m[0]), ['IS', 'NULL', 'OR', 'AND'], true) ? $m[0] : 'NEW.'.$m[0], $expression);
                    DB::unprepared("CREATE TRIGGER {$table}_check_{$i}_{$event} BEFORE {$event} ON {$table} WHEN NOT ({$qualified}) BEGIN SELECT RAISE(ABORT, 'domain constraint'); END");
                }
            } else {
                DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$table}_check_{$i}` CHECK ({$expression})");
            }
        }
    }
};
