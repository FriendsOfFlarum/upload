import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import Component from 'flarum/common/Component';
import Post from 'flarum/forum/components/Post';
import m from 'mithril';
import { jest } from '@jest/globals';
import downloadButtonInteraction from '../../../src/forum/downloadButtonInteraction';

const button = (uuid: string) => `<div data-fof-upload-download-uuid="${uuid}"><i class="fas fa-download"></i> file.zip</div>`;

/** Renders its HTML like a post body: a new string replaces the elements. */
class TestPost extends Post<any> {
  view() {
    return m('article', m.trust(this.attrs.html));
  }
  user() {
    return null;
  }
  /** Core redraws a post only when this, or another check of its own, changes. */
  freshness() {
    return this.attrs.html;
  }
}

/** Stands in for the component of flarum/messages, which is not a dependency. */
class Message extends Component<any> {
  view() {
    return m('article', m.trust(this.attrs.html));
  }
}

let root: HTMLElement;
let open: any;
let alert: any;
let canDownload = true;

const post = (canDownloadFiles?: boolean) => ({ id: () => '7', discussion: () => ({ attribute: (name: string) => ({ canDownloadFiles })[name] }) });
const render = (component: any, attrs: any) => m.render(root, m(component, attrs));
const click = () => (root.querySelector('[data-fof-upload-download-uuid]') as HTMLElement).click();

beforeAll(() => {
  bootstrapForum();
  app.boot();

  downloadButtonInteraction();
  // Registered afterwards, as the messages page is a lazy chunk.
  (window as any).flarum.reg.add('flarum-messages', 'forum/components/Message', Message);
});

beforeEach(() => {
  root = document.body.appendChild(document.createElement('div'));
  open = jest.spyOn(window, 'open').mockImplementation(() => null);
  alert = jest.spyOn(app.alerts, 'show').mockReturnValue(1);
  canDownload = true;
  app.session.csrfToken = 'token';
  jest
    .spyOn(app.forum, 'attribute')
    .mockImplementation(((name: string) => ({ apiUrl: 'http://localhost/api', 'fof-upload.canDownload': canDownload })[name]) as any);
});

afterEach(() => {
  m.render(root, null);
  root.remove();
  jest.restoreAllMocks();
});

describe('Download button in a post', () => {
  it('downloads through the post', () => {
    render(TestPost, { post: post(), html: button('abc') });
    click();

    expect(open.mock.calls).toEqual([['http://localhost/api/fof/download/abc/7/token']]);
  });

  it('still works after the post was edited', () => {
    render(TestPost, { post: post(), html: button('abc') });
    render(TestPost, { post: post(), html: `<p>Edited</p>${button('abc')}` });
    click();

    expect(open).toHaveBeenCalledTimes(1);
  });

  it("keeps other extensions' click handlers when the post is redrawn", () => {
    const other = jest.fn();

    render(TestPost, { post: post(), html: button('abc') });
    $(root).find('[data-fof-upload-download-uuid]').on('click', other);
    render(TestPost, { post: post(true), html: button('abc') });
    click();

    expect(other).toHaveBeenCalledTimes(1);
    expect(open).toHaveBeenCalledTimes(1);
  });

  it('is locked where the tag does not allow downloads', () => {
    render(TestPost, { post: post(false), html: button('abc') });
    click();

    expect(open).not.toHaveBeenCalled();
    expect(root.querySelector('.fof-upload-download-denied')).not.toBeNull();
    expect(alert).toHaveBeenCalledTimes(1);
  });

  it('follows the permission of the discussion when nothing else changes', () => {
    const element = () => root.querySelector('[data-fof-upload-download-uuid]') as HTMLElement;

    render(TestPost, { post: post(true), html: button('abc') });
    const original = element().innerHTML;

    render(TestPost, { post: post(false), html: button('abc') });
    expect(element().getAttribute('aria-disabled')).toBe('true');
    expect(element().hasAttribute('aria-label')).toBe(true);
    expect(element().querySelector('.fa-lock')).not.toBeNull();
    click();
    expect(open).not.toHaveBeenCalled();
    expect(alert).toHaveBeenCalledTimes(1);

    render(TestPost, { post: post(true), html: button('abc') });
    expect(element().classList.contains('fof-upload-download-denied')).toBe(false);
    expect(element().hasAttribute('aria-disabled')).toBe(false);
    expect(element().hasAttribute('aria-label')).toBe(false);
    expect(element().innerHTML).toBe(original);
    click();
    expect(open).toHaveBeenCalledTimes(1);

    render(TestPost, { post: post(false), html: button('abc') });
    expect(root.querySelectorAll('.fof-upload-download-reason')).toHaveLength(1);
  });
});

describe('Download button in a private message', () => {
  it('downloads without a post', () => {
    render(Message, { html: button('abc') });
    click();

    expect(open.mock.calls).toEqual([['http://localhost/api/fof/download/abc']]);
  });

  it('opens the file once, however often the message was redrawn', () => {
    render(Message, { html: button('abc') });
    render(Message, { html: button('abc') });
    click();

    expect(open).toHaveBeenCalledTimes(1);
  });

  it('still works after the message was edited', () => {
    render(Message, { html: button('abc') });
    render(Message, { html: `<p>Edited</p>${button('def')}` });
    click();

    expect(open.mock.calls).toEqual([['http://localhost/api/fof/download/def']]);
  });

  it('is locked without the download permission, and says so once', () => {
    canDownload = false;
    render(Message, { html: button('abc') });
    render(Message, { html: button('abc') });
    click();

    expect(open).not.toHaveBeenCalled();
    expect(root.querySelectorAll('.fof-upload-download-reason')).toHaveLength(1);
    expect(alert).toHaveBeenCalledTimes(1);
  });
});
