<?php

namespace ErnestDefoe\GroupMessages\Tests\integration;

use Carbon\Carbon;
use ErnestDefoe\GroupMessages\Database\Tables;
use Flarum\Testing\integration\TestCase;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use PHPUnit\Framework\Attributes\Test;

/**
 * 2.3 moves our reactions and replies off dialog_message_reactions / dialog_message_replies, because
 * fof/reactions 2.1.2 creates a dialog_message_reactions of its own. The tables are built here as
 * 2.2.1 and fof/reactions 2.1.2 build them, keys and all (fof's foreign key on reactions.id is left
 * out: fof/reactions isn't installed in these tests).
 *
 * Schema changes commit the test kit's transaction on MySQL, so these tests leave it, use rows of
 * their own, and put the fresh-install state back afterwards.
 */
class MovedTablesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-messages', 'ernestdefoe-group-messages');
    }

    #[Test]
    public function a_forum_on_2_2_1_keeps_every_reaction_and_reply_and_fof_reactions_can_then_make_its_table()
    {
        $this->outsideTheTestTransaction(function (Builder $schema, ConnectionInterface $db) {
            $this->asOn221($schema);
            $db->table(Tables::OLD_REACTIONS)->insert([
                ['id' => 5, 'message_id' => 10, 'user_id' => 1, 'reaction' => '👍', 'created_at' => '2026-12-01 10:00:00'],
                ['id' => 9, 'message_id' => 11, 'user_id' => 1, 'reaction' => '🔥', 'created_at' => null],
            ]);
            $db->table(Tables::OLD_REPLIES)->insert(['message_id' => 11, 'reply_to_id' => 10]);

            $this->moveMigration()['up']($schema);

            $this->assertFalse($schema->hasTable(Tables::OLD_REACTIONS));
            $this->assertFalse($schema->hasTable(Tables::OLD_REPLIES));
            $this->assertSame(
                [[5, 10, 1, '👍'], [9, 11, 1, '🔥']],
                $db->table(Tables::REACTIONS)->orderBy('id')->get()->map(fn ($r) => [(int) $r->id, (int) $r->message_id, (int) $r->user_id, $r->reaction])->all()
            );
            $this->assertSame('2026-12-01 10:00:00', substr((string) $db->table(Tables::REACTIONS)->where('id', 5)->value('created_at'), 0, 19));
            $this->assertSame([[11, 10]], $db->table(Tables::REPLIES)->get()->map(fn ($r) => [(int) $r->message_id, (int) $r->reply_to_id])->all());

            // A new reaction gets the next id (PostgreSQL's sequence was moved past the copied ones).
            $db->table(Tables::REACTIONS)->insert(['message_id' => 10, 'user_id' => 1, 'reaction' => '🎉']);
            $this->assertGreaterThan(9, (int) $db->table(Tables::REACTIONS)->where('reaction', '🎉')->value('id'));

            // The keys came along: deleting a message takes its reactions and replies with it.
            $db->table('dialog_messages')->where('id', 11)->delete();
            $this->assertSame(0, $db->table(Tables::REACTIONS)->where('message_id', 11)->count());
            $this->assertSame(0, $db->table(Tables::REPLIES)->count());

            // fof/reactions 2.1.2 can now make its table, foreign key names included.
            $this->asFofReactions212($schema);
            $this->assertTrue($schema->hasColumns(Tables::OLD_REACTIONS, ['dialog_message_id', 'reaction_id']));

            // And migrate again leaves both alone.
            $this->moveMigration()['up']($schema);
            $this->assertTrue($schema->hasTable(Tables::OLD_REACTIONS));
            $this->assertSame(2, $db->table(Tables::REACTIONS)->count());
        });
    }

    #[Test]
    public function a_move_that_broke_off_carries_on_when_migrate_runs_again()
    {
        $this->outsideTheTestTransaction(function (Builder $schema, ConnectionInterface $db) {
            $this->asOn221($schema);
            $db->table(Tables::OLD_REACTIONS)->insert([
                ['id' => 1, 'message_id' => 10, 'user_id' => 1, 'reaction' => '👍', 'created_at' => null],
                ['id' => 2, 'message_id' => 10, 'user_id' => 1, 'reaction' => '❤️', 'created_at' => null],
                ['id' => 3, 'message_id' => 11, 'user_id' => 1, 'reaction' => '👍', 'created_at' => null],
            ]);

            // As if the last run stopped after making the new table and copying one row.
            $schema->create(Tables::REACTIONS, fn (Blueprint $table) => Tables::reactions($table, $schema));
            $db->table(Tables::REACTIONS)->insert(['id' => 1, 'message_id' => 10, 'user_id' => 1, 'reaction' => '👍']);

            $this->moveMigration()['up']($schema);

            $this->assertFalse($schema->hasTable(Tables::OLD_REACTIONS));
            $this->assertSame([1, 2, 3], $db->table(Tables::REACTIONS)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        });
    }

    #[Test]
    public function a_forum_that_installs_group_messages_after_fof_reactions_never_touches_fofs_table()
    {
        $this->outsideTheTestTransaction(function (Builder $schema, ConnectionInterface $db) {
            // A fresh install made ours under the new names; fof's table has the old name.
            $this->asFofReactions212($schema);
            $db->table(Tables::OLD_REACTIONS)->insert(['dialog_message_id' => 10, 'user_id' => 1, 'reaction_id' => 1]);

            $this->moveMigration()['up']($schema);

            $this->assertSame(1, $db->table(Tables::OLD_REACTIONS)->count());
            $this->assertTrue($schema->hasColumns(Tables::OLD_REACTIONS, ['dialog_message_id', 'reaction_id']));
            $this->assertTrue($schema->hasTable(Tables::REACTIONS));
        });
    }

    #[Test]
    public function removing_group_messages_drops_its_own_tables_and_never_fofs()
    {
        $this->outsideTheTestTransaction(function (Builder $schema, ConnectionInterface $db) {
            $this->asFofReactions212($schema);

            // Purging runs the down migrations, newest first.
            $this->moveMigration()['down']($schema);
            $this->migration('2025_01_01_000003_create_dialog_message_replies_table')['down']($schema);
            $this->migration('2025_01_01_000002_create_dialog_message_reactions_table')['down']($schema);

            $this->assertFalse($schema->hasTable(Tables::REACTIONS));
            $this->assertFalse($schema->hasTable(Tables::REPLIES));
            $this->assertTrue($schema->hasTable(Tables::OLD_REACTIONS), "fof/reactions' table stays");
        });
    }

    #[Test]
    public function undoing_the_update_moves_them_back_for_2_2_1_while_the_old_names_are_free()
    {
        $this->outsideTheTestTransaction(function (Builder $schema, ConnectionInterface $db) {
            $db->table(Tables::REACTIONS)->insert(['id' => 4, 'message_id' => 10, 'user_id' => 1, 'reaction' => '👍']);
            $db->table(Tables::REPLIES)->insert(['message_id' => 11, 'reply_to_id' => 10]);

            $this->moveMigration()['down']($schema);

            $this->assertFalse($schema->hasTable(Tables::REACTIONS));
            $this->assertFalse($schema->hasTable(Tables::REPLIES));
            $this->assertSame([[4, 10, '👍']], $db->table(Tables::OLD_REACTIONS)->get()->map(fn ($r) => [(int) $r->id, (int) $r->message_id, $r->reaction])->all());
            $this->assertSame(1, $db->table(Tables::OLD_REPLIES)->count());

            // 2.2.1 can carry on with them, and an update moves them forward again.
            $db->table(Tables::OLD_REACTIONS)->insert(['message_id' => 11, 'user_id' => 1, 'reaction' => '🔥']);
            $this->moveMigration()['up']($schema);
            $this->assertSame(2, $db->table(Tables::REACTIONS)->count());
            $this->assertFalse($schema->hasTable(Tables::OLD_REACTIONS));
        });
    }

    #[Test]
    public function undoing_the_update_once_fof_reactions_has_the_old_name_leaves_both_tables_alone()
    {
        $this->outsideTheTestTransaction(function (Builder $schema, ConnectionInterface $db) {
            $db->table(Tables::REACTIONS)->insert(['message_id' => 10, 'user_id' => 1, 'reaction' => '👍']);
            $this->asFofReactions212($schema);
            $db->table(Tables::OLD_REACTIONS)->insert(['dialog_message_id' => 10, 'user_id' => 1, 'reaction_id' => 1]);

            $this->moveMigration()['down']($schema);

            $this->assertSame(1, $db->table(Tables::REACTIONS)->count());
            $this->assertSame(1, $db->table(Tables::OLD_REACTIONS)->count());
            $this->assertTrue($schema->hasColumns(Tables::OLD_REACTIONS, ['dialog_message_id', 'reaction_id']));
            // The replies' old name was free, so they went back.
            $this->assertTrue($schema->hasTable(Tables::OLD_REPLIES));
        });
    }

    #[Test]
    public function removing_group_messages_without_fof_reactions_drops_every_table_of_ours()
    {
        $this->outsideTheTestTransaction(function (Builder $schema) {
            $this->moveMigration()['down']($schema);
            $this->migration('2025_01_01_000003_create_dialog_message_replies_table')['down']($schema);
            $this->migration('2025_01_01_000002_create_dialog_message_reactions_table')['down']($schema);

            foreach ([Tables::REACTIONS, Tables::REPLIES, Tables::OLD_REACTIONS, Tables::OLD_REPLIES] as $table) {
                $this->assertFalse($schema->hasTable($table), $table);
            }
        });
    }

    #[Test]
    public function one_member_with_several_emoji_on_one_message_survives_undo_forward_and_removal()
    {
        $this->outsideTheTestTransaction(function (Builder $schema, ConnectionInterface $db) {
            // What 2.3 newly allows on MySQL and MariaDB: three different emoji from one member on one message.
            foreach (['👍', '🎉', '❤️'] as $emoji) {
                $db->table(Tables::REACTIONS)->insert(['message_id' => 10, 'user_id' => 1, 'reaction' => $emoji]);
            }

            $this->moveMigration()['down']($schema);
            $this->assertSame(3, $db->table(Tables::OLD_REACTIONS)->count(), 'undo keeps all three');

            $this->moveMigration()['up']($schema);
            $this->assertSame(3, $db->table(Tables::REACTIONS)->count(), 'forward again keeps all three');

            $this->moveMigration()['down']($schema);
            $this->migration('2025_01_01_000003_create_dialog_message_replies_table')['down']($schema);
            $this->migration('2025_01_01_000002_create_dialog_message_reactions_table')['down']($schema);
            foreach ([Tables::REACTIONS, Tables::REPLIES, Tables::OLD_REACTIONS, Tables::OLD_REPLIES] as $table) {
                $this->assertFalse($schema->hasTable($table), $table);
            }
        });
    }

    #[Test]
    public function an_undo_that_broke_off_carries_on_when_run_again()
    {
        $this->outsideTheTestTransaction(function (Builder $schema, ConnectionInterface $db) {
            $db->table(Tables::REACTIONS)->insert([
                ['id' => 1, 'message_id' => 10, 'user_id' => 1, 'reaction' => '👍'],
                ['id' => 2, 'message_id' => 11, 'user_id' => 1, 'reaction' => '🔥'],
            ]);

            // As if the last undo stopped after making the old table and copying one row.
            $this->asOn221($schema, keepNew: true);
            $db->table(Tables::OLD_REACTIONS)->insert(['id' => 1, 'message_id' => 10, 'user_id' => 1, 'reaction' => '👍']);

            $this->moveMigration()['down']($schema);

            $this->assertFalse($schema->hasTable(Tables::REACTIONS));
            $this->assertSame([1, 2], $db->table(Tables::OLD_REACTIONS)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        });
    }

    /** Builds both tables exactly as Group Messages 2.2.1 did (generated key names, its unique index). */
    private function asOn221(Builder $schema, bool $keepNew = false): void
    {
        if (! $keepNew) {
            $schema->dropIfExists(Tables::REPLIES);
            $schema->dropIfExists(Tables::REACTIONS);
        }

        $schema->create(Tables::OLD_REACTIONS, function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('message_id');
            $table->unsignedInteger('user_id');
            $table->string('reaction', 60);
            $table->dateTime('created_at')->nullable();
            $table->unique(['message_id', 'user_id', 'reaction'], 'gm_reactions_unique');
            $table->index('message_id');
            $table->foreign('message_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        $schema->create(Tables::OLD_REPLIES, function (Blueprint $table) {
            $table->unsignedInteger('message_id')->primary();
            $table->unsignedInteger('reply_to_id');
            $table->foreign('message_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
            $table->foreign('reply_to_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
        });
    }

    /** fof/reactions 2.1.2's 2026_12_21_000000_create_dialog_message_reactions_table, less its key on reactions. */
    private function asFofReactions212(Builder $schema): void
    {
        $schema->create(Tables::OLD_REACTIONS, function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('dialog_message_id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('reaction_id');
            $table->timestamps();
            $table->unique(['dialog_message_id', 'user_id'], 'dm_reactions_message_user_unique');
            $table->index(['dialog_message_id', 'reaction_id'], 'dm_reactions_message_reaction_index');
            $table->foreign('dialog_message_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    private function moveMigration(): array
    {
        return $this->migration('2026_12_22_000000_move_tables_to_group_messages_names');
    }

    private function migration(string $name): array
    {
        return require dirname(__DIR__, 2)."/migrations/$name.php";
    }

    /**
     * Runs $test with conversation 1 (messages 10 and 11 by the admin) and no open transaction,
     * then drops what it made and puts the fresh-install state back.
     *
     * @param callable(Builder, ConnectionInterface): void $test
     */
    private function outsideTheTestTransaction(callable $test): void
    {
        $this->app();
        $db = $this->database();
        $schema = $db->getSchemaBuilder();
        $db->rollBack();

        // The kit turns key checks off to load fixtures; these tests prove the keys, so on again.
        $schema->enableForeignKeyConstraints();
        if ($db->getDriverName() === 'pgsql') {
            $db->statement("SET session_replication_role = 'origin'");
        }

        $now = Carbon::now();
        $db->table('dialogs')->insert(['id' => 1, 'type' => 'direct', 'created_at' => $now, 'updated_at' => $now]);
        $db->table('dialog_messages')->insert([
            ['id' => 10, 'dialog_id' => 1, 'number' => 1, 'user_id' => 1, 'content' => '<t><p>One</p></t>', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 11, 'dialog_id' => 1, 'number' => 2, 'user_id' => 1, 'content' => '<t><p>Two</p></t>', 'created_at' => $now, 'updated_at' => $now],
        ]);

        try {
            $test($schema, $db);
        } finally {
            $schema->dropIfExists(Tables::OLD_REPLIES);
            $schema->dropIfExists(Tables::OLD_REACTIONS);
            $schema->dropIfExists(Tables::REPLIES);
            $schema->dropIfExists(Tables::REACTIONS);
            $schema->create(Tables::REACTIONS, fn (Blueprint $table) => Tables::reactions($table, $schema));
            $schema->create(Tables::REPLIES, fn (Blueprint $table) => Tables::replies($table));
            $db->table('dialog_messages')->whereIn('id', [10, 11])->delete();
            $db->table('dialogs')->where('id', 1)->delete();
            $db->beginTransaction();
        }
    }
}
