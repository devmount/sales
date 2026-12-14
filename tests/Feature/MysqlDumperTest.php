<?php

namespace Tests\Feature;

use App\Services\MysqlDumper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use SplFileObject;
use Tests\TestCase;

/**
 * Works on its own table without RefreshDatabase, as creating tables would commit its transaction anyway
 */
class MysqlDumperTest extends TestCase
{
    private string $dumpFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dumpFile = sys_get_temp_dir() . '/' . uniqid('dump-') . '.sql';
        Schema::dropIfExists('dump_test');
        Schema::create('dump_test', function (Blueprint $table) {
            $table->id();
            $table->text('text')->nullable();
            $table->decimal('amount', 10, 2)->nullable();
            $table->double('ratio')->nullable();
            $table->boolean('flag')->default(false);
            $table->dateTime('at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('dump_test');
        @unlink($this->dumpFile);
        parent::tearDown();
    }

    /**
     * Statements of the dump, split the same way as BackupRestoreService::importDump()
     */
    private function statements(): array
    {
        $statements = [];
        $statement = '';
        foreach (new SplFileObject($this->dumpFile) as $line) {
            $statement .= $line;
            if (str_ends_with(rtrim($line), ';')) {
                $statements[] = $statement;
                $statement = '';
            }
        }
        $this->assertSame('', trim($statement));
        return $statements;
    }

    #[Test]
    public function it_is_used_for_mysql_connections(): void
    {
        $this->assertInstanceOf(MysqlDumper::class, DbDumperFactory::createFromConnection('mysql'));
    }

    #[Test]
    public function it_dumps_every_table_with_foreign_key_checks_disabled(): void
    {
        (new MysqlDumper())->dumpToFile($this->dumpFile);

        $dump = file_get_contents($this->dumpFile);
        $this->assertStringStartsWith("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n", $dump);
        $this->assertStringEndsWith("SET FOREIGN_KEY_CHECKS=1;\n", $dump);
        foreach (Schema::getTableListing(DB::getDatabaseName(), false) as $table) {
            $this->assertStringContainsString("DROP TABLE IF EXISTS `$table`;\nCREATE TABLE `$table`", $dump);
        }
    }

    #[Test]
    public function it_restores_all_values_unchanged(): void
    {
        $texts = [null, "it's \"quoted\"", 'back\\slash', 'ends with;', "line\nbreak;\r\nnext", "nul\0byte", 'Ümläut 🎉', ''];
        foreach ($texts as $i => $text) {
            DB::table('dump_test')->insert([
                'text' => $text,
                'amount' => $i % 2 ? null : '1234.56',
                'ratio' => 0.1 + $i / 3,
                'flag' => $i % 2 === 0,
                'at' => $i % 2 ? null : '2026-12-14 13:37:00',
            ]);
        }
        // More rows than one INSERT statement holds
        DB::table('dump_test')->insert(array_fill(0, 150, ['text' => 'bulk']));
        $expected = DB::table('dump_test')->orderBy('id')->get();

        (new MysqlDumper())->dumpToFile($this->dumpFile);
        Schema::drop('dump_test');
        foreach ($this->statements() as $statement) {
            if (str_contains($statement, '`dump_test`')) {
                DB::unprepared($statement);
            }
        }

        $this->assertEquals($expected, DB::table('dump_test')->orderBy('id')->get());
    }

    #[Test]
    public function it_dumps_all_tables_at_the_same_point_in_time(): void
    {
        // A second connection writes while the dump is running, right after the table structure was read
        config(['database.connections.writer' => config('database.connections.' . config('database.default'))]);
        $written = false;
        DB::listen(function ($query) use (&$written) {
            if (!$written && str_contains($query->sql, 'SHOW CREATE TABLE `dump_test`')) {
                $written = true;
                DB::connection('writer')->table('dump_test')->insert(['text' => 'written during dump']);
            }
        });

        (new MysqlDumper())->dumpToFile($this->dumpFile);

        $this->assertTrue($written);
        $this->assertSame(1, DB::table('dump_test')->count());
        $this->assertStringNotContainsString('written during dump', file_get_contents($this->dumpFile));
    }

    #[Test]
    public function it_does_not_commit_an_open_transaction(): void
    {
        DB::beginTransaction();
        DB::table('dump_test')->insert(['text' => 'uncommitted']);

        (new MysqlDumper())->dumpToFile($this->dumpFile);
        DB::rollBack();

        $this->assertStringContainsString('uncommitted', file_get_contents($this->dumpFile));
        $this->assertSame(0, DB::table('dump_test')->count());
    }
}
