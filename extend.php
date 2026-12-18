<?php

namespace ErnestDefoe\GroupMessages;

use ErnestDefoe\GroupMessages\Access\GroupDialogPolicy;
use ErnestDefoe\GroupMessages\Api\GroupCreationThrottler;
use ErnestDefoe\GroupMessages\Api\GroupEndpoints;
use ErnestDefoe\GroupMessages\Api\GroupFields;
use ErnestDefoe\GroupMessages\Api\MessageEndpoints;
use ErnestDefoe\GroupMessages\Api\MessageFields;
use ErnestDefoe\GroupMessages\Listener\HandOverWhenUserLeft;
use ErnestDefoe\GroupMessages\Search\DialogFulltextFilter;
use Flarum\Extend;
use Flarum\Messages\Access\MessagingPermission;
use Flarum\Messages\Api\Resource\DialogMessageResource;
use Flarum\Messages\Api\Resource\DialogResource;
use Flarum\Messages\Dialog;
use Flarum\Messages\Dialog\Event\UserLeft;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\Search\DialogSearcher;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\User\User;
use Illuminate\Support\Arr;

// Group dialogs are stored with type 'group' by GroupDialogManager, server-side.
// flarum/messages' DialogResource checks `type` against Dialog::$types only
// when a client writes it, and `type` is read-only there, so no registration
// of the type is needed (flarum/messages 2.1 also lists 'group' itself).

// Lazily resolve a class at most once per request — the dialog-resource
// closures below only run for API requests, so this avoids resolving GroupFields
// twice (fields + title mutator) and never resolves on non-API page loads.
$resolved = [];
$once = function (string $class) use (&$resolved) {
    return $resolved[$class] ??= resolve($class);
};

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less'),

    new Extend\Locales(__DIR__.'/locale'),

    // Companion relations on flarum/messages' Dialog. groupDetail holds the
    // name/icon/owner for group dialogs; moderators are the promoted managers.
    // readStates mirrors the participants but WITH the dialog_user pivot's
    // last_read_message_id, which flarum/messages' own users() relation omits —
    // eager-loading it lets seenBy() read receipts off a hydrated collection
    // instead of firing a pivot query per dialog (the old N+1).
    (new Extend\Model(Dialog::class))
        ->hasOne('groupDetail', GroupDialog::class, 'dialog_id')
        ->belongsToMany('moderators', User::class, 'group_dialog_moderators', 'dialog_id', 'user_id')
        ->relationship('readStates', fn (Dialog $dialog) => $dialog
            ->belongsToMany(User::class, 'dialog_user', 'dialog_id', 'user_id')
            ->withPivot('last_read_message_id')),

    // Reaction + reply relations on dialog messages.
    (new Extend\Model(DialogMessage::class))
        ->hasMany('reactions', DialogMessageReaction::class, 'message_id')
        ->hasOne('replyRecord', DialogMessageReply::class, 'message_id'),

    // Reaction (react/unreact) endpoints + reaction/reply fields on messages.
    // Eager-load reactions/replyRecord on list+show so a message list isn't N+1.
    (new Extend\ApiResource(DialogMessageResource::class))
        ->endpoints(fn () => MessageEndpoints::get())
        ->fields(fn () => MessageFields::added())
        ->endpoint(['index', 'show'], fn ($endpoint) => $endpoint->eagerLoad(['reactions', 'replyRecord']))
        // A message search spans conversations, and each included group reads
        // its members, detail, moderators and read states: loaded once for the page, not
        // once per group. One conversation's stream has one dialog to load.
        ->endpoint('index', fn ($endpoint) => $endpoint->eagerLoad(
            fn (array $included, $context) => in_array('dialog', $included, true) && ! Arr::get($context->request->getQueryParams(), 'filter.dialog')
                ? ['dialog.users', 'dialog.groupDetail', 'dialog.moderators', 'dialog.readStates']
                : []
        )),

    // Group create + management endpoints on the dialogs resource. GroupFields/
    // GroupEndpoints are resolved AT MOST ONCE per request via $once() (the
    // resource-building closures only run for API requests, and GroupFields was
    // previously resolved twice — for fields() and the title mutator). The group
    // metadata relations are eager-loaded on list+show so the field getters read
    // hydrated relations instead of re-querying per dialog.
    (new Extend\ApiResource(DialogResource::class))
        ->endpoints(fn () => $once(GroupEndpoints::class)->get())
        ->fields(fn () => $once(GroupFields::class)->added())
        ->field('title', fn ($field) => $once(GroupFields::class)->titleMutator()($field))
        // Flarum 2.1's group names: only on groups core runs, not ours.
        ->field('name', fn ($field) => $once(GroupFields::class)->nameMutator()($field))
        ->field('canRename', fn ($field) => $once(GroupFields::class)->canRenameMutator()($field))
        // Flarum 2.1's "Add people" and member removal: owner and moderators only in ours.
        ->field('canAddMembers', fn ($field) => $once(GroupFields::class)->canManageMembersMutator()($field))
        ->field('canRemoveMembers', fn ($field) => $once(GroupFields::class)->canManageMembersMutator()($field))
        ->endpoint(['index', 'show'], fn ($endpoint) => $endpoint
            ->eagerLoad(['groupDetail', 'moderators', 'users', 'readStates'])
            // Each conversation's latest message carries its reactions and reply.
            ->eagerLoadWhenIncluded(['lastMessage' => ['lastMessage.reactions', 'lastMessage.replyRecord']])),

    // flarum/messages 2.0.0 decides who may write in a dialog with a
    // `canSendMessage` field (it hides the composer). Groups answer it with
    // their own rule; on rc.8 the field doesn't exist.
    (new Extend\Conditional())
        ->when(class_exists(MessagingPermission::class), fn () => [
            (new Extend\ApiResource(DialogResource::class))
                ->field('canSendMessage', fn ($field) => $once(GroupFields::class)->canSendMessageMutator()($field)),
        ]),

    // Finding a conversation by who it is with, or by a group's name: the
    // Messages page's search box lists these above the matching messages.
    (new Extend\SearchDriver(DatabaseSearchDriver::class))
        ->setFulltext(DialogSearcher::class, DialogFulltextFilter::class),

    (new Extend\ThrottleApi())
        ->set('groupMessagesNewGroups', GroupCreationThrottler::class),

    (new Extend\Policy())
        ->modelPolicy(Dialog::class, GroupDialogPolicy::class),

    // Flarum 2.1 leaves groups itself; an owner leaving one of ours hands it on.
    // Flarum 2.0 has no such event (::class loads nothing), so it never fires there.
    (new Extend\Event())
        ->listen(UserLeft::class, HandOverWhenUserLeft::class),
];
