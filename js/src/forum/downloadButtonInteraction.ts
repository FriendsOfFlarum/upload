import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import Alert from 'flarum/common/components/Alert';
import type Component from 'flarum/common/Component';
import Post from 'flarum/forum/components/Post';

/**
 * How long a denial alert stays on screen before dismissing itself.
 *
 * Core's AlertManager only dismisses on click, so the timeout is applied here
 * against the identifier returned by show().
 */
const ALERT_TIMEOUT = 4500;

function showDenialAlert(message: string): void {
  const id = app.alerts.show(Alert, { type: 'error' }, message);

  setTimeout(() => app.alerts.dismiss(id), ALERT_TIMEOUT);
}

/**
 * TODO: replace FA_STYLE_CLASSES, FA_UTILITY_CLASSES and swapToLockIcon() with
 * core's `flarum/common/utils/applyIconStyle`, reading the forced style from
 * `app.forum.attribute('fontAwesomeForcedStyle')`.
 *
 * Neither exists in flarum/core v2.0.0-rc.5, which this builds against — they
 * are only on the framework's main branch — so importing them now would break
 * against the released dependency. The local implementation below mirrors
 * applyIconStyle's behaviour, minus the brand-icon special case (irrelevant for
 * a padlock). Once core ships them, this whole block collapses to:
 *
 *   const style = app.forum.attribute<string | null>('fontAwesomeForcedStyle');
 *   icon.className = `icon ${applyIconStyle('fa-solid fa-lock', style ?? '')}`;
 */

/**
 * FontAwesome style classes, in both FA7 long form and the legacy short form.
 * Icon names and utility classes (fa-fw, fa-spin) also begin with `fa-`, so the
 * list is explicit rather than pattern-based.
 */
const FA_STYLE_CLASSES = new Set([
  'fa',
  'fas',
  'far',
  'fal',
  'fat',
  'fad',
  'fab',
  'fa-solid',
  'fa-regular',
  'fa-light',
  'fa-thin',
  'fa-duotone',
  'fa-brands',
  'fa-sharp',
  'fa-sharp-duotone',
]);

/**
 * FontAwesome utility classes that are not icon names: sizing, fixed width,
 * rotation, animation and list markers. These must survive an icon swap.
 */
const FA_UTILITY_CLASSES =
  /^fa-(fw|ul|li|border|pull-(left|right)|spin|pulse|rotate-\d+|flip-(horizontal|vertical|both)|stack(-[12]x)?|inverse|beat|fade|bounce|shake|spin-pulse|spin-reverse|2xs|xs|sm|lg|xl|2xl|\d+x)$/;

/**
 * Point an existing icon element at the padlock glyph.
 *
 * Only the icon *name* is replaced; every style class already on the element is
 * kept. That matters because a forum may force a FontAwesome style globally —
 * rewriting each icon's style classes — so hardcoding `fa-solid` (or overriding
 * the glyph from CSS, which is keyed to the declared class) would fight that and
 * silently render the wrong icon, or none.
 */
function swapToLockIcon(icon: Element): void {
  const classes = icon.className.split(/\s+/).filter(Boolean);

  // Drop only the old icon name. Style classes, sizing/utility classes and any
  // non-FontAwesome classes all survive.
  const kept = classes.filter((cls) => FA_STYLE_CLASSES.has(cls) || FA_UTILITY_CLASSES.test(cls) || !cls.startsWith('fa-'));

  // Nothing recognisable to preserve: fall back to a plain FA7 solid padlock.
  if (!kept.some((cls) => FA_STYLE_CLASSES.has(cls))) {
    kept.push('fa-solid');
  }

  icon.className = [...kept, 'fa-lock'].join(' ');
}

/** How to take back what markDenied() changed, for each locked download. */
const locked = new WeakMap<HTMLElement, () => void>();

/**
 * Mark a rendered download as locked.
 *
 * The file name and size are left alone — a locked download still has to say
 * what it is — and the reason is appended as its own element rather than
 * replacing anything.
 *
 * The icon is swapped by rewriting its classes rather than by overriding the
 * glyph in CSS: a forum can force a FontAwesome style globally, which rewrites
 * every icon's classes, so a stylesheet rule keyed to the declared class would
 * silently stop matching. The swap preserves whatever style is already applied.
 *
 * Colours are left alone deliberately. Greying the control out reads as broken
 * rather than locked; the padlock and the stated reason carry the meaning.
 */
function markDenied(el: HTMLElement): void {
  if (locked.has(el)) return;

  const ariaLabel = el.getAttribute('aria-label');
  const icons = Array.from(el.querySelectorAll('i'), (icon) => ({ icon, className: icon.className }));

  el.classList.add('fof-upload-download-denied');
  el.setAttribute('aria-disabled', 'true');

  el.querySelectorAll('i').forEach((icon) => {
    swapToLockIcon(icon);
  });

  const reasonText = app.translator.trans('fof-upload.forum.states.permission_required', {}, true);

  const reason = document.createElement('div');
  reason.className = 'Button fof-upload-download-reason';
  reason.textContent = reasonText;

  // The visible reason is decorative for assistive tech, which gets the same
  // information from aria-disabled plus this label.
  el.setAttribute('aria-label', `${el.textContent?.trim() ?? ''} — ${reasonText}`);
  el.appendChild(reason);

  locked.set(el, () => {
    el.classList.remove('fof-upload-download-denied');
    el.removeAttribute('aria-disabled');
    icons.forEach(({ icon, className }) => (icon.className = className));
    reason.remove();

    if (ariaLabel === null) el.removeAttribute('aria-label');
    else el.setAttribute('aria-label', ariaLabel);
  });
}

/** Take the lock off again, once the download is allowed. */
function unmarkDenied(el: HTMLElement): void {
  locked.get(el)?.();
  locked.delete(el);
}

interface DownloadContext {
  /** Whether the actor may not download here. The server checks again. */
  denied: boolean;
  /** The post the download starts from. Left out where there is none, like in a private message. */
  postId?: string;
}

function downloadUrl(uuid: string, postId?: string): string {
  const url = `${app.forum.attribute('apiUrl')}/fof/download/${encodeURIComponent(uuid)}`;

  // Without a post, the server scopes the download to every discussion the file was posted in.
  if (postId === undefined) return url;

  return `${url}/${encodeURIComponent(postId)}/${encodeURIComponent(app.session.csrfToken ?? '')}`;
}

/**
 * Make the download buttons rendered inside a post or message work.
 *
 * Safe to run again on the same elements: editing or restoring replaces the
 * rendered HTML, so this has to follow every update, not just the first render.
 */
function bindDownloadButtons($targets: JQuery, { denied, postId }: DownloadContext): void {
  // Mark gated downloads so they read as deliberately locked rather than
  // broken. The element still renders — the requirement is that users without
  // permission can see a download exists.
  $targets.each((_: number, el: HTMLElement) => (denied ? markDenied(el) : unmarkDenied(el)));

  // Namespaced, so that click handlers of other extensions survive an update.
  $targets.off('click.fofUpload').on('click.fofUpload', (e: JQuery.TriggeredEvent) => {
    e.preventDefault();
    e.stopPropagation();

    if (denied) {
      showDenialAlert(app.translator.trans('fof-upload.forum.states.unauthorized', {}, true));
      return;
    }

    const target = e.currentTarget as HTMLElement;

    window.open(downloadUrl(target.dataset.fofUploadDownloadUuid || '', postId));
  });
}

const BUTTON_SELECTOR = '[data-fof-upload-download-uuid]';

export default function downloadButtonInteraction(): void {
  const canDownload = () => !!app.forum.attribute<boolean>('fof-upload.canDownload');

  // A post is only redrawn for changes of its own, unlike a move to another tag.
  extend(Post.prototype, 'oninit', function (this: InstanceType<typeof Post>) {
    this.subtree.check(() => {
      const discussion = this.attrs.post.discussion();

      return discussion ? discussion.attribute('canDownloadFiles') : undefined;
    });
  });

  extend(Post.prototype, ['oncreate', 'onupdate'], function (this: InstanceType<typeof Post>) {
    // Covers both the global permission and per-tag scoping (flarum/tags).
    // canDownloadInTag is only present when tags is enabled, so an undefined
    // value must not block the click.
    const discussion = this.attrs.post.discussion();
    const canDownloadInTag = discussion?.attribute('canDownloadFiles') as boolean | undefined;

    bindDownloadButtons(this.$(BUTTON_SELECTOR), {
      denied: !canDownload() || canDownloadInTag === false,
      postId: this.attrs.post.id() ?? '',
    });
  });

  // flarum/messages is optional and loads its page lazily. Where it is not
  // enabled, this never runs.
  extend('ext:flarum/messages/forum/components/Message', ['oncreate', 'onupdate'], function (this: Component) {
    bindDownloadButtons(this.$(BUTTON_SELECTOR), { denied: !canDownload() });
  });
}
