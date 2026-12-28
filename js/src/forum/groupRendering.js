import app from 'flarum/forum/app';
import { override, extend } from 'flarum/common/extend';
import classList from 'flarum/common/utils/classList';
import Link from 'flarum/common/components/Link';
import Icon from 'flarum/common/components/Icon';
import Button from 'flarum/common/components/Button';
import Avatar from 'flarum/common/components/Avatar';
import humanTime from 'flarum/common/helpers/humanTime';
import highlight from 'flarum/common/helpers/highlight';

import GroupManageModal from './components/GroupManageModal';
import GroupReactions from './components/GroupReactions';

// flarum/messages' DialogListItem, MessagesPageHero and MessageStream live in an
// async chunk (only DialogsDropdown is in the main bundle), so they're
// undefined at initializer time. reg.onLoad fires the handler immediately if
// the module is already registered, otherwise when its chunk loads — the
// correct seam for extending lazy components.
const reg = flarum.reg;

/** A circular group glyph: the chosen emoji, or a fallback people icon. */
export function groupIcon(dialog) {
  const emoji = (dialog.attribute('iconUrl') || '').trim();
  return (
    <span className="GroupMessages-icon">{emoji ? <span className="GroupMessages-icon-emoji">{emoji}</span> : <Icon name="fas fa-users" />}</span>
  );
}

/**
 * A group Group Messages runs: started from its New group form, with an owner.
 * Flarum 2.1 starts groups of its own (same 'group' type), which core renders
 * and manages itself; those are left alone.
 */
export function isManagedGroup(dialog) {
  return dialog.type() === 'group' && dialog.attribute('isManagedGroup') !== false;
}

/**
 * "Group settings" in a managed group's menu. Flarum 2.1 lets anyone who can
 * write rename a group; in ours the owner and moderators do, from Manage.
 */
function addManageGroup(items, dialog) {
  if (items.has('rename')) items.remove('rename');

  items.add(
    'manageGroup',
    <Button icon="fas fa-users-cog" onclick={() => app.modal.show(GroupManageModal, { dialog })}>
      {app.translator.trans('ernestdefoe-group-messages.forum.manage.title')}
    </Button>,
    50
  );
}

export default function applyGroupRendering() {
  // ----- Dialog list item: group icon + group name instead of a recipient.
  reg.onLoad('flarum-messages', 'forum/components/DialogListItem', (DialogListItem) => {
    override(DialogListItem.prototype, 'view', function (original, vnode) {
      const dialog = this.attrs.dialog;
      if (!isManagedGroup(dialog)) return original(vnode);

      const unread = dialog.unreadCount();
      const actions = this.attrs.actions ? this.actionItems().toArray() : [];
      // flarum/messages 2.0 says when the last message is the reader's own.
      const lastMessage = dialog.lastMessage();
      const preview = this.preview ? this.preview() : lastMessage ? lastMessage.contentPlain()?.slice(0, 80) : '';

      return (
        <li
          className={classList('DialogListItem', 'DialogListItem--group', {
            'DialogListItem--unread': unread,
            'DialogListItem--actions': actions.length,
            active: this.attrs.active,
          })}
        >
          <Link href={app.route.dialog(dialog)} className={classList('DialogListItem-button', { active: this.attrs.active })}>
            <div className="DialogListItem-avatar">
              {groupIcon(dialog)}
              {!!unread && (
                <div className="Bubble Bubble--primary">
                  <span aria-hidden="true">{unread}</span>
                  <span className="sr-only">
                    {app.translator.trans('ernestdefoe-group-messages.forum.dialog.unread_count_text', { count: unread })}
                  </span>
                </div>
              )}
            </div>
            <div className="DialogListItem-content">
              <div className="DialogListItem-title">
                <span className="DialogListItem-name">{dialog.title()}</span>
                {humanTime(dialog.lastMessageAt())}
              </div>
              <div className="DialogListItem-lastMessage">{preview}</div>
            </div>
          </Link>
          {/* Beside the link, not inside it, as flarum/messages 2.0 has it: a button nested in a link is neither to a browser nor a screen reader. */}
          {!!actions.length && <div className="DialogListItem-actions">{actions}</div>}
        </li>
      );
    });
  });

  // ----- The open conversation: the page's hero heads it (flarum/messages
  // 2.1.0-beta.4+), so the group icon and "Group settings" go there.
  reg.onLoad('flarum-messages', 'forum/components/MessagesPageHero', (MessagesPageHero) => {
    override(MessagesPageHero.prototype, 'avatar', function (original, ...args) {
      const dialog = this.attrs.dialog;
      return dialog && isManagedGroup(dialog) ? groupIcon(dialog) : original(...args);
    });

    extend(MessagesPageHero.prototype, 'controlItems', function (items) {
      const dialog = this.attrs.dialog;
      if (dialog && isManagedGroup(dialog)) addManageGroup(items, dialog);
    });
  });

  // ----- Global search (flarum/messages 2.0): a group message is in the
  // group, not a "conversation with" whichever member happens to be listed.
  reg.onLoad('flarum-messages', 'forum/components/MessageSearchResult', (MessageSearchResult) => {
    extend(MessageSearchResult.prototype, 'contentItems', function (items) {
      const message = this.attrs.message;
      const dialog = message.dialog();
      if (!dialog || !isManagedGroup(dialog) || !items.has('text')) return;

      items.setContent(
        'text',
        <div className="MessageSearchResult-text">
          <div className="MessageSearchResult-title">
            <span className="MessageSearchResult-conversation">{dialog.title()}</span>
            {humanTime(message.createdAt())}
          </div>
          <div className="MessageSearchResult-excerpt">{highlight(message.contentPlain() ?? '', this.highlightRegExp(), 175)}</div>
        </div>
      );
    });
  });

  // ----- Reactions bar + "seen by" avatars under dialog messages.
  reg.onLoad('flarum-messages', 'forum/components/Message', (Message) => {
    extend(Message.prototype, 'footerItems', function (items) {
      items.add('groupReactions', <GroupReactions message={this.attrs.message} />, 5);
    });

    // Read receipts: small avatars on a group's last message for the other
    // participants who have read up to it (from the dialog's seenBy field).
    extend(Message.prototype, 'footerItems', function (items) {
      const message = this.attrs.message;
      const dialog = message.dialog && message.dialog();
      if (!dialog || dialog.type() !== 'group') return;
      if (Number(message.id()) !== Number(dialog.lastMessageId())) return;

      const selfId = app.session.user && app.session.user.id();
      const ids = (dialog.attribute('lastMessageSeenByIds') || []).filter((id) => String(id) !== String(selfId));
      const users = ids.map((id) => app.store.getById('users', String(id))).filter(Boolean);
      if (!users.length) return;

      const names = users.map((u) => u.username()).join(', ');

      items.add(
        'groupSeenBy',
        <div className="GroupSeenBy" title={app.translator.trans('ernestdefoe-group-messages.forum.dialog.seen_by', { names }, true)}>
          {users.map((u) => (
            <Avatar user={u} />
          ))}
        </div>,
        -10
      );
    });
  });
}
