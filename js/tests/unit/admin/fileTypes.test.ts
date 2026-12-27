import { permissionSlug } from '../../../src/admin/utils/fileTypes';

describe('permissionSlug', () => {
  it.each([
    ['Images', 'images'],
    ['Vidéos & More', 'videos-more'],
    ['Große Dateien', 'grosse-dateien'],
    ['0', '0'],
  ])('is readable for %s', (label, slug) => {
    expect(permissionSlug(label)).toBe(slug);
  });

  it('tells labels it cannot spell apart', () => {
    const labels = [
      '图片',
      '视频',
      'Фото',
      'Видео',
      'صور',
      'ハ',
      'バ',
      '😀',
      '😁',
      'Fotos 图片',
      'Fotos 视频',
      'Fotos',
      'Fotos 😀',
      'C',
      'C++',
      'C#',
    ];
    const slugs = labels.map(permissionSlug);

    expect(new Set(slugs).size).toBe(labels.length);
    slugs.forEach((slug) => expect(slug).toMatch(/^[a-z0-9]+(-[a-z0-9]+)*$/));
  });

  it('is the same for the same label', () => {
    expect(permissionSlug(' 图片 ')).toBe(permissionSlug('图片'));
    expect(permissionSlug('Фото')).toBe(permissionSlug('фото'));
  });

  it("fits the permission's column, still telling long labels apart", () => {
    const [a, b] = ['a', 'b'].map((end) => permissionSlug('Large images '.repeat(10) + end));

    expect(`fof-upload.upload-mime.${a}`.length).toBeLessThanOrEqual(90);
    expect(a).not.toBe(b);
  });
});
