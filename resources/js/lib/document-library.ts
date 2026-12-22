import type { DocumentLabel, LibrarySettings, ProjectFile } from '@/types';

export const defaults: LibrarySettings = {
    layout: 'list',
    category: null,
    tags: [],
    source: 'any',
    kind: 'any',
    expiry: 'any',
    sort: 'newest',
};
export const kinds = {
    any: 'All file types',
    image: 'Images',
    pdf: 'PDFs',
    word: 'Word & text',
    sheet: 'Spreadsheets',
    slides: 'Presentations',
    video: 'Videos',
    archive: 'Archives',
    other: 'Other files',
};
export const expiryOptions = {
    any: 'All expiry dates',
    active: 'Not expired',
    expired: 'Expired',
    '30': 'Next 30 days',
    '60': 'Next 60 days',
    '90': 'Next 90 days',
    none: 'No expiry',
};
export const sorts = {
    newest: 'Newest first',
    oldest: 'Oldest first',
    name: 'Name A–Z',
    expiry: 'Earliest expiry',
    size: 'Largest first',
    category: 'Category A–Z',
};

function fileKind(file: ProjectFile) {
    if (file.is_image) return 'image';
    const extension =
        (file.original_name ?? file.name).split('.').pop()?.toLowerCase() ?? '';
    const groups = {
        pdf: ['pdf'],
        word: ['doc', 'docx', 'odt', 'rtf', 'txt', 'md'],
        sheet: ['xls', 'xlsx', 'xlsm', 'ods', 'csv', 'numbers'],
        slides: ['ppt', 'pptx', 'odp', 'key'],
        video: ['mp4', 'mov', 'webm', 'avi', 'mkv', 'm4v'],
        archive: ['zip', 'rar', '7z', 'tar', 'gz'],
    };
    return (
        Object.entries(groups).find(([, extensions]) =>
            extensions.includes(extension),
        )?.[0] ?? 'other'
    );
}

// Date-only expiry values and the morning reminder job both use UTC days.
export function daysLeft(date: string, today: string) {
    return (Date.parse(date) - Date.parse(today)) / 86400000;
}

export function filterFiles(
    files: ProjectFile[],
    labels: DocumentLabel[],
    settings: LibrarySettings,
    search: string,
    today: string,
) {
    const names = new Map(labels.map((l) => [l.id, l.name]));
    const term = search.trim().toLowerCase();
    const { source, kind, category, tags, expiry, sort } = settings;
    const categoryName = (file: ProjectFile) =>
        names.get(file.category_id ?? 0) ?? '';
    return files
        .filter((file) => {
            if (source !== 'any' && file.source !== source) return false;
            if (kind !== 'any' && fileKind(file) !== kind) return false;
            if (
                category !== null &&
                (file.source !== 'document' ||
                    (file.category_id ?? 0) !== category)
            )
                return false;
            if (!tags.every((id) => file.tag_ids?.includes(id))) return false;
            if (expiry !== 'any') {
                if (file.source !== 'document') return false;
                if (!file.expires_on) {
                    if (expiry !== 'none') return false;
                } else {
                    const days = daysLeft(file.expires_on, today);
                    if (
                        expiry === 'none' ||
                        (expiry === 'expired'
                            ? days >= 0
                            : days < 0 ||
                              (expiry !== 'active' && days > Number(expiry)))
                    )
                        return false;
                }
            }
            return (
                !term ||
                [
                    file.name,
                    file.original_name,
                    file.task?.title,
                    categoryName(file),
                    ...(file.tag_ids?.map((id) => names.get(id)) ?? []),
                ].some((t) => t?.toLowerCase().includes(term))
            );
        })
        .sort((a, b) => {
            switch (sort) {
                case 'name':
                    return a.name.localeCompare(b.name);
                case 'category':
                    return (categoryName(a) || '\uffff').localeCompare(
                        categoryName(b) || '\uffff',
                    );
                case 'expiry':
                    return (a.expires_on ?? '9999-12-31').localeCompare(
                        b.expires_on ?? '9999-12-31',
                    );
                case 'size':
                    return (b.size ?? -1) - (a.size ?? -1);
                case 'oldest':
                    return a.created_at.localeCompare(b.created_at);
                case 'newest':
                    return b.created_at.localeCompare(a.created_at);
            }
        });
}
