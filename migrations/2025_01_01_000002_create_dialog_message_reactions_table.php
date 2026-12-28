<?php

use ErnestDefoe\GroupMessages\Database\Tables;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// Emoji reactions on dialog messages (group and direct dialogs). Until 2.3 this made
// dialog_message_reactions, a name fof/reactions 2.1.2 now uses for a table of its own: a new
// install makes group_messages_reactions straight away, and never touches fof's table.
// (2026_12_22_000000 moves an existing forum's table.)
return [
    'up' => function (Builder $schema) {
        $schema->create(Tables::REACTIONS, fn (Blueprint $table) => Tables::reactions($table, $schema));
    },
    // Removing Group Messages drops ours, under its new name or (moved back by an undo) its old one,
    // and the old name only when the table there is ours: fof/reactions' has other columns.
    'down' => function (Builder $schema) {
        $schema->dropIfExists(Tables::REACTIONS);

        if ($schema->hasTable(Tables::OLD_REACTIONS) && $schema->hasColumns(Tables::OLD_REACTIONS, ['message_id', 'reaction'])) {
            $schema->drop(Tables::OLD_REACTIONS);
        }
    },
];
