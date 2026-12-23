<?php

use ErnestDefoe\GroupMessages\Database\Tables;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// Reply references: a message can point at an earlier message in the same dialog. Until 2.3 this
// made dialog_message_replies, a name flarum/messages could well take for a feature of its own;
// a new install makes group_messages_replies. (2026_12_22_000000 moves an existing forum's table.)
// Quoting is a frontend-only composer action and needs no storage.
return [
    'up' => function (Builder $schema) {
        $schema->create(Tables::REPLIES, fn (Blueprint $table) => Tables::replies($table));
    },
    // Ours under either name; the old name only when the table there is ours.
    'down' => function (Builder $schema) {
        $schema->dropIfExists(Tables::REPLIES);

        if ($schema->hasTable(Tables::OLD_REPLIES) && $schema->hasColumns(Tables::OLD_REPLIES, ['message_id', 'reply_to_id'])) {
            $schema->drop(Tables::OLD_REPLIES);
        }
    },
];
