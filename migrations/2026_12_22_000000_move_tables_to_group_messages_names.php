<?php

use ErnestDefoe\GroupMessages\Database\Tables;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Forums on Group Messages 2.2.1 or earlier: move our reactions and replies to their new names,
 * rows and all.
 *
 * The new table is made under its own name, so every key, index and sequence gets a name of its own
 * (never the old one, which fof/reactions 2.1.2's table now uses), the rows are copied, and the old
 * table is dropped only once every row is in the new one. Run again after breaking off, it carries on.
 *
 * Only a table that is OURS moves: one with all of $marks among its columns. fof/reactions'
 * dialog_message_reactions has dialog_message_id and reaction_id and is never read, renamed or dropped.
 */
$move = function (Builder $schema, string $old, string $new, array $marks, array $match, callable $define): void {
    if (! $schema->hasTable($old) || ! $schema->hasColumns($old, $marks)) {
        return;
    }

    if (! $schema->hasTable($new)) {
        $schema->create($new, fn (Blueprint $table) => $define($table, $schema));
    }

    $db = $schema->getConnection();

    // Rows copied before a break are skipped by the new table's keys.
    $db->table($old)->orderBy($match[0])->chunk(500, function ($rows) use ($db, $new) {
        $db->table($new)->insertOrIgnore($rows->map(fn ($row) => (array) $row)->all());
    });

    $missing = $db->table($old.' as o')
        ->whereNotExists(function (Query $query) use ($new, $match) {
            $query->select("n.$match[0]")->from($new.' as n');

            foreach ($match as $column) {
                $query->whereColumn("n.$column", "o.$column");
            }
        })
        ->count();

    if ($missing > 0) {
        throw new RuntimeException("Group Messages: $missing row(s) of $old did not reach $new, so $old was kept. Run `php flarum migrate` again.");
    }

    // Copied ids leave PostgreSQL's sequence behind; MySQL and SQLite move theirs on insert.
    if ($db->getDriverName() === 'pgsql' && $schema->hasColumn($new, 'id')) {
        $table = $db->getTablePrefix().$new;
        $db->statement("select setval(pg_get_serial_sequence(?, 'id'), coalesce((select max(id) from \"$table\"), 1), (select count(*) from \"$table\") > 0)", [$table]);
    }

    $schema->drop($old);
};

/*
 * Group Messages 2.2.1's own definitions, for moving back when an update to this version is undone, with two
 * differences its code doesn't notice: the unique index gets a name from the table prefix (2.2.1 named it
 * gm_reactions_unique) and the reaction column compares byte for byte.
 */
$as221Reactions = function (Blueprint $table, Builder $schema) {
    $table->bigIncrements('id');
    $table->unsignedInteger('message_id');
    $table->unsignedInteger('user_id');
    $reaction = $table->string('reaction', 60);
    // Byte for byte, as in 2.3: a member may have several different emoji on one message by now, which
    // utf8mb4_unicode_ci would count as one (2.2.1 works with it, and its own bug is gone too).
    if (in_array($schema->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
        $reaction->collation('utf8mb4_bin');
    }
    $table->dateTime('created_at')->nullable();
    $table->unique(['message_id', 'user_id', 'reaction'], $schema->getConnection()->getTablePrefix().'gm_reactions_unique');
    $table->index('message_id');
    $table->foreign('message_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
    $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
};
$as221Replies = function (Blueprint $table) {
    $table->unsignedInteger('message_id')->primary();
    $table->unsignedInteger('reply_to_id');
    $table->foreign('message_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
    $table->foreign('reply_to_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
};

return [
    'up' => function (Builder $schema) use ($move) {
        $move($schema, Tables::OLD_REACTIONS, Tables::REACTIONS, ['message_id', 'reaction'], ['message_id', 'user_id', 'reaction'], [Tables::class, 'reactions']);
        $move($schema, Tables::OLD_REPLIES, Tables::REPLIES, ['message_id', 'reply_to_id'], ['message_id'], fn ($table) => Tables::replies($table));
    },
    // Undoing this update (the Extension Manager can) moves them back for 2.2.1, but only while the old
    // name is ours or free: once fof/reactions 2.1.2 has made its table there, they stay put (2.2.1 can't run
    // beside it anyway), and removing Group Messages still drops them through their create migrations.
    'down' => function (Builder $schema) use ($move, $as221Reactions, $as221Replies) {
        // A table already under the old name is skipped only when it isn't ours; when it is (an undo that
        // broke off), the move carries on.
        if (! $schema->hasTable(Tables::OLD_REACTIONS) || $schema->hasColumns(Tables::OLD_REACTIONS, ['message_id', 'reaction'])) {
            $move($schema, Tables::REACTIONS, Tables::OLD_REACTIONS, ['message_id', 'reaction'], ['message_id', 'user_id', 'reaction'], $as221Reactions);
        }
        if (! $schema->hasTable(Tables::OLD_REPLIES) || $schema->hasColumns(Tables::OLD_REPLIES, ['message_id', 'reply_to_id'])) {
            $move($schema, Tables::REPLIES, Tables::OLD_REPLIES, ['message_id', 'reply_to_id'], ['message_id'], $as221Replies);
        }
    },
];
