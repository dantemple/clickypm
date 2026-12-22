import { router } from '@inertiajs/react';
import { toast } from 'sonner';
import type { UploadCallbacks } from '@/components/file-upload';
import {
    destroy as destroyDocumentRoute,
    store as storeDocumentRoute,
    update as updateDocumentRoute,
} from '@/routes/projects/documents';

const visitOptions = {
    preserveScroll: true,
    preserveState: true,
    // Nothing else on the page depends on the project's documents.
    only: ['documents'],
    onError: (errors: Record<string, string>) => {
        toast.error(Object.values(errors)[0] ?? 'Something went wrong');
    },
};

export function uploadDocument(
    projectId: number,
    file: File,
    callbacks: UploadCallbacks,
    category: number | null,
    tags: number[],
    restricted = false,
): void {
    router.post(
        storeDocumentRoute.url({ project: projectId }),
        { files: [file], restricted, category_id: category, tag_ids: tags },
        {
            ...visitOptions,
            forceFormData: true,
            onProgress: (event) => callbacks.onProgress(event?.percentage ?? 0),
            onFinish: callbacks.onFinish,
        },
    );
}

export function shareDocument(
    projectId: number,
    documentId: number,
    shared: boolean,
): void {
    router.patch(
        updateDocumentRoute.url({ project: projectId, document: documentId }),
        { shared_with_clients: shared },
        visitOptions,
    );
}

export function deleteDocument(projectId: number, documentId: number): void {
    router.delete(
        destroyDocumentRoute.url({ project: projectId, document: documentId }),
        {
            ...visitOptions,
            onSuccess: () => {
                toast.success('Document moved to Trash for 30 days');
            },
        },
    );
}
