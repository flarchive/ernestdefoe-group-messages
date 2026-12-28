<?php

namespace ErnestDefoe\GroupMessages\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * Group Messages' two tables beside flarum/messages' own.
 *
 * Until 2.3 they were dialog_message_reactions and dialog_message_replies. fof/reactions 2.1.2
 * creates a dialog_message_reactions of its own, with other columns, so on a forum with both its
 * migration failed on ours. Ours now carry the extension's name, which neither core nor FoF uses.
 */
final class Tables
{
    public const REACTIONS = 'group_messages_reactions';

    public const REPLIES = 'group_messages_replies';

    /** Where 2.2.1 and earlier kept them. */
    public const OLD_REACTIONS = 'dialog_message_reactions';

    public const OLD_REPLIES = 'dialog_message_replies';

    /**
     * One row per (message, user, reaction): a user can add several distinct reactions to a message,
     * not the same one twice. message_id and user_id reference INT UNSIGNED columns.
     */
    public static function reactions(Blueprint $table, Builder $schema): void
    {
        $table->bigIncrements('id');
        $table->unsignedInteger('message_id');
        $table->unsignedInteger('user_id');
        $reaction = $table->string('reaction', 60);

        // Compared byte for byte: under MySQL's and MariaDB's utf8mb4_unicode_ci every emoji
        // equals every other, so 👍 and 🎉 from one member on one message broke the unique key.
        if (in_array($schema->getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $reaction->collation('utf8mb4_bin');
        }

        $table->dateTime('created_at')->nullable();

        // The generated name passes MySQL's 64 characters once the table prefix is longer than
        // 5 characters, so it is named, and from the prefix: index names are schema-wide on
        // PostgreSQL and SQLite, and two forums can share one database.
        $table->unique(['message_id', 'user_id', 'reaction'], $schema->getConnection()->getTablePrefix().'gm_reaction_unique');
        $table->index('message_id');

        $table->foreign('message_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
        $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
    }

    /**
     * A message can point at an earlier message in the same dialog, keyed by the replying message.
     * If the replied-to message is deleted, the reference goes; the reply itself stays.
     */
    public static function replies(Blueprint $table): void
    {
        $table->unsignedInteger('message_id')->primary();
        $table->unsignedInteger('reply_to_id');

        $table->foreign('message_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
        $table->foreign('reply_to_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
    }
}
