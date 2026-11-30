<script setup>
import { uiLocale } from '@/lib/locale';
import { ref, reactive, computed, watch } from 'vue';
import { Head, Link, router, usePage, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import FileThumbnail from '@/Components/FileThumbnail.vue';
import NewFolderModal from '@/Components/NewFolderModal.vue';
import RenameModal from '@/Components/RenameModal.vue';
import MoveModal from '@/Components/MoveModal.vue';
import ShareModal from '@/Components/ShareModal.vue';
import AddToPlaylistModal from '@/Components/AddToPlaylistModal.vue';
import PreviewModal from '@/Components/PreviewModal.vue';
import CoverPicker from '@/Components/CoverPicker.vue';
import FolderCover from '@/Components/FolderCover.vue';
import FolderAppearanceModal from '@/Components/FolderAppearanceModal.vue';
import { accentVars, folderColor, themeByKey } from '@/lib/folderThemes';
import SaveButton from '@/Components/SaveButton.vue';
import TagInput from '@/Components/TagInput.vue';
import { useChunkedUpload, isZipName } from '@/Composables/useChunkedUpload';
import Modal from '@/Components/Modal.vue';
import { useTrans } from '@/Composables/useTrans';
import { PhotoIcon, BookOpenIcon, WrenchScrewdriverIcon,
    FolderIcon,
    FolderPlusIcon,
    DocumentPlusIcon,
    PencilSquareIcon,
    FolderArrowDownIcon,
    ArrowUpTrayIcon,
    LinkIcon,
    MagnifyingGlassIcon,
    HomeIcon,
    ChevronLeftIcon as CrumbSepIcon,
    EllipsisVerticalIcon,
    ArrowDownTrayIcon,
    TrashIcon,
    ShareIcon,
    PencilIcon,
    ArrowsRightLeftIcon,
    DocumentDuplicateIcon,
    GlobeAltIcon,
    QueueListIcon,
    DocumentMagnifyingGlassIcon,
    InformationCircleIcon,
    ChevronDownIcon,
    ChevronUpIcon,
    PauseIcon,
    PlayIcon,
    XMarkIcon,
    ArrowPathIcon,
    Squares2X2Icon,
    ListBulletIcon,
    CheckIcon,
    ArchiveBoxArrowDownIcon,
    SwatchIcon,
    TagIcon,
    ArchiveBoxIcon,
} from '@heroicons/vue/24/outline';

const props = defineProps({
    currentFolder: Object,
    breadcrumbs: Array,
    folders: Array,
    files: Array,
    filters: Object,
    thesisPresets: { type: Object, default: () => ({ departments: [], subjects: [] }) },
    folderLook: { type: Object, default: null },
    archiveRules: { type: Array, default: () => [] },
});

const { t } = useTrans();
const page = usePage();

const can = computed(() => page.props.permissions ?? {});
const remoteUploadEnabled = computed(() => page.props.appSettings?.remoteUploadEnabled ?? false);

const search = ref(props.filters.q ?? '');
const selected = reactive({ files: new Set(), folders: new Set() });
const fileInput = ref(null);
const folderInput = ref(null);
const dragOver = ref(false);
const draggedItems = ref(null); // { files: [id...], folders: [id...] } while dragging an item within the app
const dropTargetFolderId = ref(undefined); // undefined = none, null = root breadcrumb

const newFolderModal = ref(false);
const renameTarget = ref(null);
const moveTarget = ref(null);
const shareTarget = ref(null);
const playlistTarget = ref(null);
const previewFile = ref(null);
const coverTarget = ref(null);

// ---- Folder look: colour, college theme, logo and cover (inherited from the folders above) ----
const appearanceTarget = ref(null);
const look = computed(() => props.folderLook ?? null);
const lookColor = computed(() => folderColor(look.value));
const hasLook = computed(() => !!(look.value && (look.value.color || look.value.theme || look.value.logo_url || look.value.cover_url)));
const pageStyle = computed(() => (lookColor.value ? accentVars(lookColor.value) : {}));
function editCurrentLook() {
    appearanceTarget.value = { id: props.currentFolder.id, name: props.currentFolder.name, ...(look.value?.own ?? {}) };
}

// ---- Archive category of a file (صادر، وارد…), picked by hand or left to the automatic sorting ----
const archiveTarget = ref(null);
const archiveSaving = ref(false);
async function setArchive(file, payload) {
    archiveSaving.value = true;
    try {
        await window.axios.put(route('files.archive', file.id), payload, { headers: { Accept: 'application/json' } });
        archiveTarget.value = null;
        router.reload({ only: ['files'] });
    } finally {
        archiveSaving.value = false;
    }
}

function isMediaFile(file) {
    return /^(video|audio)\//.test(file.mime_type ?? '');
}

// ---- Folder info panel (type + researcher/supervisor/thesis/publisher/etc.) ----
const showFolderInfo = ref(false);
const folderInfoFields = [
    'thesis_title', 'researcher_name', 'degree', 'supervisor_name', 'university', 'college', 'department', 'subject',
    'keywords', 'abstract', 'publication_year', 'defense_date', 'language', 'pages', 'iqdr_receipt', 'publisher', 'digital_library',
];



function makeFolderInfoForm(folder) {
    return useForm({
        folder_type: folder?.folder_type ?? 'files',
        ...Object.fromEntries(folderInfoFields.map((field) => [field, folder?.[field] ?? ''])),
    });
}

// The office editor (on the server): open Word/Excel/PowerPoint/PDF files to edit, and new documents.
const officeEditor = computed(() => !!page.props.appSettings?.officeEditor);
const OFFICE_EXT = ['docx', 'odt', 'rtf', 'txt', 'doc', 'docm', 'dotx', 'xlsx', 'ods', 'csv', 'xls', 'xlsm', 'pptx', 'odp', 'ppt', 'ppsx', 'pdf'];
const isOfficeFile = (f) => officeEditor.value && OFFICE_EXT.includes((f.extension || f.name?.split('.').pop() || '').toLowerCase());
function newDocument(type) {
    router.post(route('office.create'), { type, folder_id: props.currentFolder?.id ?? null });
}

const folderInfoForm = ref(makeFolderInfoForm(props.currentFolder));

watch(
    () => props.currentFolder?.id,
    () => {
        folderInfoForm.value = makeFolderInfoForm(props.currentFolder);
    },
);

// A folder turned into a thesis starts with the college's university and college.
watch(
    () => folderInfoForm.value.folder_type,
    (type) => {
        if (type !== 'thesis') return;
        if (!folderInfoForm.value.university) folderInfoForm.value.university = props.thesisPresets.university ?? '';
        if (!folderInfoForm.value.college) folderInfoForm.value.college = props.thesisPresets.college ?? '';
    },
);

// Warn while typing when another thesis already has (nearly) this title: the repository rejects duplicates.
const similarTheses = ref([]);
let similarTimer;
watch(
    () => folderInfoForm.value.thesis_title,
    (title) => {
        clearTimeout(similarTimer);
        if (!title || title.trim().length < 8 || folderInfoForm.value.folder_type !== 'thesis') { similarTheses.value = []; return; }
        similarTimer = setTimeout(async () => {
            try {
                similarTheses.value = (await window.axios.get(route('theses.similar'), { params: { title, except: props.currentFolder?.id } })).data;
            } catch { similarTheses.value = []; }
        }, 500);
    },
);

function saveFolderInfo() {
    if (!props.currentFolder) return;
    folderInfoForm.value.put(route('folders.update', props.currentFolder.id), { preserveScroll: true });
}

const {
    uploads,
    uploadMany,
    uploadFolderTree,
    clearFinished,
    pause: pauseUpload,
    resume: resumeUpload,
    cancel: cancelUpload,
    interrupted,
    resumeInterrupted,
    dismissInterrupted,
} = useChunkedUpload({
    onUploaded: () => router.reload({ only: ['folders', 'files'] }),
});

// Zip files: picked or dropped files that include a .zip first ask whether
// to unpack them on upload ("رفع واستخراج") or keep them as they are.
const zipChoice = ref(null); // { files: File[], folderId, zipCount }

function startUpload(fileList, folderId) {
    const files = Array.from(fileList);
    const zipCount = files.filter((f) => isZipName(f.name)).length;
    if (zipCount && can.value.upload !== false) {
        zipChoice.value = { files, folderId, zipCount };
        return;
    }
    uploadMany(files, folderId);
}

function resolveZipChoice(extract) {
    const choice = zipChoice.value;
    zipChoice.value = null;
    if (choice) uploadMany(choice.files, choice.folderId, { extract });
}

// «استخراج هنا» on a zip already uploaded.
const extracting = ref(null); // file id being unpacked
const extractNotice = ref(null); // { ok: bool, text }

function extractSummary(x) {
    let text = t('zip.extracted', 'تم الاستخراج إلى المجلد «:folder» (:files ملف).', { folder: x.folder.name, files: x.files });
    if (x.skipped_count) text += ' ' + t('zip.skipped', 'تم تخطي :count ملف غير مسموح بنوعه.', { count: x.skipped_count });
    return text;
}

async function extractZip(file) {
    if (extracting.value) return;
    extracting.value = file.id;
    extractNotice.value = { ok: true, text: t('zip.extracting', 'جارِ استخراج «:name»…', { name: file.name }) };
    try {
        const { data } = await window.axios.post(route('files.extract', file.id), {}, { headers: { Accept: 'application/json' } });
        extractNotice.value = { ok: true, text: extractSummary(data.extracted) };
        router.reload({ only: ['folders', 'files'] });
    } catch (e) {
        const errors = e.response?.data?.errors;
        extractNotice.value = {
            ok: false,
            text: (errors && Object.values(errors).flat()[0]) || e.response?.data?.message || t('zip.failed', 'تعذّر استخراج الملف المضغوط.'),
        };
    } finally {
        extracting.value = null;
    }
}

const resumeFileInput = ref(null);
const resumeTarget = ref(null);

function pickFileToResume(pending) {
    resumeTarget.value = pending;
    resumeFileInput.value?.click();
}

function onResumeFileChosen(event) {
    const file = event.target.files[0];
    event.target.value = '';
    if (!file || !resumeTarget.value) return;

    const matched = resumeInterrupted(resumeTarget.value, file, props.currentFolder?.id ?? null);
    if (!matched) {
        alert(t('upload.resume_mismatch', 'الملف الذي اخترته لا يطابق اسم وحجم الرفع المتوقّف. الرجاء اختيار نفس الملف.'));
    }
    resumeTarget.value = null;
}

function goToFolder(id) {
    clearSelection();
    router.get(route('dashboard'), { folder: id }, { preserveState: true });
}

function runSearch() {
    router.get(route('dashboard'), { q: search.value, folder: props.currentFolder?.id }, { preserveState: true });
}

function changeSort(sort) {
    router.get(route('dashboard'), { ...props.filters, sort, folder: props.currentFolder?.id }, { preserveState: true });
}

// Click opens a folder / previews a file. Once something is selected (tick box, Ctrl/Cmd/Shift
// click, or "select all"), clicks add and remove items instead, which works the same on phones.
function toggleSelect(type, id) {
    const set = selected[type];
    set.has(id) ? set.delete(id) : set.add(id);
}

function onItemClick(type, item, event) {
    const key = type === 'file' ? 'files' : 'folders';
    if (selectionCount.value > 0 || event.ctrlKey || event.metaKey || event.shiftKey) {
        toggleSelect(key, item.id);
        return;
    }
    type === 'file' ? openPreview(item) : goToFolder(item.id);
}

const selectionCount = computed(() => selected.files.size + selected.folders.size);
const totalItems = computed(() => props.folders.length + props.files.length);
const allSelected = computed(() => totalItems.value > 0 && selectionCount.value === totalItems.value);

function clearSelection() {
    selected.files.clear();
    selected.folders.clear();
}

function toggleSelectAll() {
    if (allSelected.value) {
        clearSelection();
        return;
    }
    props.folders.forEach((f) => selected.folders.add(f.id));
    props.files.forEach((f) => selected.files.add(f.id));
}

// Folder contents as cards (grid) or as a list; remembered on this device.
const viewMode = ref((() => {
    try {
        return localStorage.getItem('filenest.viewMode') === 'list' ? 'list' : 'grid';
    } catch {
        return 'grid';
    }
})());
const isList = computed(() => viewMode.value === 'list');

function setViewMode(mode) {
    viewMode.value = mode;
    try {
        localStorage.setItem('filenest.viewMode', mode);
    } catch {
        // Private mode: the choice just isn't remembered.
    }
}

function formatDate(value) {
    if (!value) return '';
    try {
        return new Date(value).toLocaleDateString(uiLocale(), { year: 'numeric', month: 'short', day: 'numeric' });
    } catch {
        return '';
    }
}

function onFilesChosen(event) {
    startUpload(event.target.files, props.currentFolder?.id ?? null);
    event.target.value = '';
}

function onFolderChosen(event) {
    uploadFolderTree(event.target.files, props.currentFolder?.id ?? null);
    event.target.value = '';
}

function isExternalFileDrag(event) {
    return Array.from(event.dataTransfer?.types ?? []).includes('Files');
}

function onContainerDragOver(event) {
    if (isExternalFileDrag(event)) {
        dragOver.value = true;
    }
}

function onDrop(event) {
    dragOver.value = false;
    if (event.dataTransfer.files.length) {
        startUpload(event.dataTransfer.files, props.currentFolder?.id ?? null);
    }
}

function onDragStartItem(event, type, id) {
    const key = type === 'file' ? 'files' : 'folders';
    const inSelection = selected[key].has(id);

    draggedItems.value = inSelection
        ? { files: [...selected.files], folders: [...selected.folders] }
        : { files: type === 'file' ? [id] : [], folders: type === 'folder' ? [id] : [] };

    event.dataTransfer.effectAllowed = 'move';
    // Required by some browsers (notably Firefox) for the drop to fire at all.
    event.dataTransfer.setData('text/plain', 'filenest-item');
}

function onDragEndItem() {
    draggedItems.value = null;
    dropTargetFolderId.value = undefined;
}

function onDragOverDropTarget(event, folderId) {
    if (draggedItems.value) {
        if (draggedItems.value.folders.includes(folderId)) return; // can't drop a folder onto itself
        dropTargetFolderId.value = folderId;
    } else if (isExternalFileDrag(event)) {
        dropTargetFolderId.value = folderId;
    }
}

function onDropOnTarget(event, folderId) {
    dropTargetFolderId.value = undefined;

    if (draggedItems.value) {
        if (draggedItems.value.folders.includes(folderId)) {
            draggedItems.value = null;
            return;
        }
        moveItemsInto(draggedItems.value, folderId);
        draggedItems.value = null;
        return;
    }

    if (event.dataTransfer.files.length) {
        startUpload(event.dataTransfer.files, folderId);
    }
}

function moveOne(url, data) {
    return new Promise((resolve) => {
        router.put(url, data, { preserveScroll: true, preserveState: true, onFinish: resolve });
    });
}

async function moveItemsInto(items, targetFolderId) {
    for (const id of items.files) {
        const file = props.files.find((f) => f.id === id);
        if (file && file.folder_id === targetFolderId) continue;
        await moveOne(route('files.update', id), { folder_id: targetFolderId });
    }

    for (const id of items.folders) {
        if (id === targetFolderId) continue;
        const folder = props.folders.find((f) => f.id === id);
        if (folder && folder.parent_id === targetFolderId) continue;
        await moveOne(route('folders.update', id), { parent_id: targetFolderId });
    }

    clearSelection();
    router.reload({ only: ['folders', 'files'] });
}

function downloadSelection() {
    const params = new URLSearchParams();
    selected.files.forEach((id) => params.append('file_ids[]', id));
    selected.folders.forEach((id) => params.append('folder_ids[]', id));
    window.location.href = `${route('files.download-zip')}?${params.toString()}`;
}

function deleteSelection() {
    if (!confirm(t('confirm.delete_selection', 'هل أنت متأكد من نقل العناصر المحددة إلى سلة المحذوفات؟'))) return;
    selected.files.forEach((id) => router.delete(route('files.destroy', id), { preserveScroll: true }));
    selected.folders.forEach((id) => router.delete(route('folders.destroy', id), { preserveScroll: true }));
    clearSelection();
}

function deleteOne(type, id) {
    if (!confirm(t('confirm.delete_one', 'هل أنت متأكد من نقل هذا العنصر إلى سلة المحذوفات؟'))) return;
    router.delete(type === 'file' ? route('files.destroy', id) : route('folders.destroy', id), { preserveScroll: true });
}

function openPreview(file) {
    previewFile.value = file;
}

function togglePublic(folder) {
    router.put(route('folders.update', folder.id), { is_public: !folder.is_public }, { preserveScroll: true });
}

function copyPublicLink(folder) {
    const url = route('guest.show', folder.id);
    const done = () => window.alert(t('folder.public_link_copied', 'تم نسخ رابط المجلد العام:') + '\n' + url);
    if (navigator.clipboard?.writeText) {
        navigator.clipboard.writeText(url).then(done, () => window.prompt(t('folder.public_link', 'رابط المجلد العام'), url));
    } else {
        window.prompt(t('folder.public_link', 'رابط المجلد العام'), url);
    }
}

function copyOne(type, id) {
    const url = type === 'file' ? route('files.copy', id) : route('folders.copy', id);
    router.post(url, { folder_id: props.currentFolder?.id ?? null, parent_id: props.currentFolder?.id ?? null }, { preserveScroll: true });
}

function uploadFromUrl() {
    const url = window.prompt(t('upload.from_url_prompt', 'أدخل رابط الملف المراد رفعه:'));
    if (!url) return;

    router.post(
        route('uploads.remote'),
        { url, folder_id: props.currentFolder?.id ?? null },
        { preserveScroll: true, onSuccess: () => router.reload({ only: ['folders', 'files'] }) },
    );
}
</script>

<template>
    <Head :title="t('nav.dashboard', 'ملفاتي')" />

    <AppLayout>
        <template #header>
            <div class="flex items-center gap-3">
                <nav class="hidden min-w-0 items-center gap-1 text-sm text-gray-500 sm:flex dark:text-gray-400">
                    <button
                        @click="goToFolder(null)"
                        @dragover.prevent="onDragOverDropTarget($event, null)"
                        @dragleave="dropTargetFolderId = undefined"
                        @drop.prevent.stop="onDropOnTarget($event, null)"
                        class="shrink-0 rounded px-1 hover:text-gray-900 dark:hover:text-gray-100"
                        :class="{ 'bg-[var(--accent-100)] text-[var(--accent-700)] ring-2 ring-[var(--accent-400)]': dropTargetFolderId === null }"
                    >
                        {{ t('nav.dashboard', 'ملفاتي') }}
                    </button>
                    <template v-for="crumb in breadcrumbs" :key="crumb.id">
                        <span>/</span>
                        <button
                            @click="goToFolder(crumb.id)"
                            @dragover.prevent="onDragOverDropTarget($event, crumb.id)"
                            @dragleave="dropTargetFolderId = undefined"
                            @drop.prevent.stop="onDropOnTarget($event, crumb.id)"
                            class="truncate rounded px-1 hover:text-gray-900 dark:hover:text-gray-100"
                            :class="{ 'bg-[var(--accent-100)] text-[var(--accent-700)] ring-2 ring-[var(--accent-400)]': dropTargetFolderId === crumb.id }"
                        >
                            {{ crumb.name }}
                        </button>
                    </template>
                </nav>
                <div class="ms-auto flex items-center gap-2">
                    <div class="relative">
                        <MagnifyingGlassIcon class="pointer-events-none absolute start-2.5 top-2.5 h-4 w-4 text-gray-400" />
                        <input
                            v-model="search"
                            @keyup.enter="runSearch"
                            type="search"
                            :placeholder="t('action.search', 'بحث') + '...'"
                            class="w-48 rounded-full border-gray-300 py-1.5 ps-8 text-sm focus:border-[var(--accent-500)] focus:ring-[var(--accent-500)] dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:placeholder-gray-400"
                        />
                    </div>
                </div>
            </div>
        </template>

        <div
            class="relative min-h-full p-6"
            :style="pageStyle"
            @dragover.prevent="onContainerDragOver"
            @dragleave.prevent="dragOver = false"
            @drop.prevent="onDrop"
        >
            <!-- Folder path on phones: الرئيسية / المجلد / ... each part opens that folder -->
            <nav class="-mx-1 mb-4 flex items-center gap-1 overflow-x-auto whitespace-nowrap rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-600 sm:hidden dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300">
                <button
                    @click="goToFolder(null)"
                    class="flex shrink-0 items-center gap-1 rounded px-1 py-0.5"
                    :class="breadcrumbs.length ? 'text-[var(--accent-600)] hover:underline' : 'font-semibold text-gray-900 dark:text-gray-100'"
                >
                    <HomeIcon class="h-4 w-4" />
                    {{ t('guest.home', 'الرئيسية') }}
                </button>
                <template v-for="(crumb, i) in breadcrumbs" :key="'m' + crumb.id">
                    <CrumbSepIcon class="h-3.5 w-3.5 shrink-0 text-gray-400 ltr:rotate-180" />
                    <button
                        @click="goToFolder(crumb.id)"
                        class="shrink-0 rounded px-1 py-0.5"
                        :class="i < breadcrumbs.length - 1 ? 'text-[var(--accent-600)] hover:underline' : 'font-semibold text-gray-900 dark:text-gray-100'"
                    >
                        {{ crumb.name }}
                    </button>
                </template>
            </nav>

            <div v-if="dragOver" class="absolute inset-4 z-10 flex items-center justify-center rounded-xl border-4 border-dashed border-[var(--accent-500)] bg-[var(--accent-50)]/80 text-lg font-medium text-[var(--accent-700)] dark:bg-gray-800/90">
                {{ t('upload.drop_here', 'أفلت الملفات هنا للرفع') }}
            </div>

            <!-- Uploads left unfinished by a previous page load/crash -->
            <div v-if="interrupted.length" class="mb-4 space-y-2">
                <div
                    v-for="pending in interrupted"
                    :key="pending.identifier"
                    class="flex items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/30 dark:text-amber-300"
                >
                    <ArrowPathIcon class="h-5 w-5 shrink-0" />
                    <span class="min-w-0 flex-1 truncate">
                        {{ t('upload.resume_pending', 'رفع لم يكتمل لـ ":name" — أعد اختيار الملف نفسه للاستكمال من حيث توقّف.', { name: pending.name }) }}
                    </span>
                    <button @click="pickFileToResume(pending)" class="shrink-0 rounded-md bg-amber-600 px-3 py-1 font-medium text-white hover:bg-amber-700">
                        {{ t('upload.resume', 'استكمال') }}
                    </button>
                    <button @click="dismissInterrupted(pending)" class="shrink-0 text-amber-500 hover:text-amber-700">
                        <XMarkIcon class="h-5 w-5" />
                    </button>
                </div>
            </div>
            <input ref="resumeFileInput" data-testid="resume-file-input" type="file" class="hidden" @change="onResumeFileChosen" />

            <!-- The folder's cover band: its picture or its college theme, with its logo -->
            <FolderCover
                v-if="currentFolder && hasLook"
                class="mb-4"
                :look="look"
                :title="currentFolder.name"
                :subtitle="look.theme ? t('theme.' + look.theme, themeByKey(look.theme)?.name || '') : ''"
            >
                <button
                    v-if="can.rename_folder"
                    type="button"
                    data-testid="folder-look-edit"
                    class="ms-auto flex shrink-0 items-center gap-1 rounded-lg bg-white/20 px-2.5 py-1.5 text-xs font-medium text-white backdrop-blur hover:bg-white/30"
                    @click="editCurrentLook"
                >
                    <SwatchIcon class="h-4 w-4" /> {{ t('folder_look.edit', 'تغيير المظهر') }}
                </button>
            </FolderCover>
            <p v-if="currentFolder && hasLook && look.inherited_from && !look.own?.theme && !look.own?.color" class="-mt-2 mb-4 text-xs text-gray-400">
                {{ t('folder_look.inherited', 'المظهر مأخوذ من المجلد «:name».', { name: look.inherited_from.name }) }}
            </p>

            <!-- Folder info: researcher/supervisor/thesis/publisher/etc. -->
            <div v-if="currentFolder" class="mb-6 rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
                <button
                    data-testid="folder-info-toggle"
                    @click="showFolderInfo = !showFolderInfo"
                    class="flex w-full items-center justify-between px-4 py-3 text-sm font-medium text-gray-700 dark:text-gray-300"
                >
                    <span class="flex items-center gap-2">
                        <InformationCircleIcon class="h-5 w-5 text-gray-400" /> {{ t('folder.info', 'معلومات المجلد') }}
                    </span>
                    <ChevronUpIcon v-if="showFolderInfo" class="h-4 w-4 text-gray-400" />
                    <ChevronDownIcon v-else class="h-4 w-4 text-gray-400" />
                </button>
                <form
                    v-if="showFolderInfo"
                    data-testid="folder-info-form"
                    @submit.prevent="saveFolderInfo"
                    class="grid grid-cols-1 gap-4 border-t border-gray-100 p-4 sm:grid-cols-2 lg:grid-cols-3 dark:border-gray-700"
                >
                    <div class="sm:col-span-2 lg:col-span-3">
                        <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.type', 'نوع المجلد') }}</label>
                        <div class="flex gap-4 text-sm text-gray-700 dark:text-gray-300">
                            <label class="flex items-center gap-1.5">
                                <input
                                    v-model="folderInfoForm.folder_type"
                                    type="radio"
                                    value="files"
                                    :disabled="!can.rename_folder"
                                    class="border-gray-300 text-[var(--accent-600)] focus:ring-[var(--accent-500)]"
                                />
                                {{ t('folder.type_files', 'ملفات') }}
                            </label>
                            <label class="flex items-center gap-1.5">
                                <input
                                    v-model="folderInfoForm.folder_type"
                                    type="radio"
                                    value="thesis"
                                    :disabled="!can.rename_folder"
                                    class="border-gray-300 text-[var(--accent-600)] focus:ring-[var(--accent-500)]"
                                />
                                {{ t('folder.type_thesis', 'أطروحة') }}
                            </label>
                        </div>
                    </div>
                    <template v-if="folderInfoForm.folder_type === 'thesis'">
                        <div class="sm:col-span-2 lg:col-span-3">
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.thesis_title', 'عنوان الرسالة') }}</label>
                            <input v-model="folderInfoForm.thesis_title" :disabled="!can.rename_folder" type="text" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                            <div v-if="similarTheses.length" class="mt-1 rounded-md bg-amber-50 p-2 text-xs text-amber-800 dark:bg-amber-900/30 dark:text-amber-200">
                                {{ t('folder.similar_titles', 'يوجد عنوان مشابه (المستودع يرفض التكرار):') }}
                                <a v-for="s in similarTheses" :key="s.id" :href="route('dashboard', { folder: s.id })" class="mt-0.5 block underline">
                                    {{ s.title }}<span v-if="s.researcher"> — {{ s.researcher }}</span><span v-if="s.year"> ({{ s.year }})</span> · {{ s.similarity }}%
                                </a>
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.researcher_name', 'اسم الباحث') }}</label>
                            <input v-model="folderInfoForm.researcher_name" :disabled="!can.rename_folder" type="text" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.degree', 'الدرجة') }}</label>
                            <select v-model="folderInfoForm.degree" :disabled="!can.rename_folder" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800">
                                <option value="">{{ t('folder.degree_none', '— غير محددة —') }}</option>
                                <option value="diploma">{{ t('folder.degree_diploma', 'دبلوم عالي') }}</option>
                                <option value="master">{{ t('folder.degree_master', 'ماجستير') }}</option>
                                <option value="phd">{{ t('folder.degree_phd', 'دكتوراه') }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.supervisor_name', 'المشرف') }}</label>
                            <input v-model="folderInfoForm.supervisor_name" :disabled="!can.rename_folder" type="text" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.university', 'الجامعة') }}</label>
                            <input v-model="folderInfoForm.university" :disabled="!can.rename_folder" type="text" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.college', 'الكلية') }}</label>
                            <input v-model="folderInfoForm.college" :disabled="!can.rename_folder" type="text" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.department', 'القسم') }}</label>
                            <input v-model="folderInfoForm.department" :disabled="!can.rename_folder" type="text" list="thesis-departments" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.subject', 'الموضوع العام') }}</label>
                            <input v-model="folderInfoForm.subject" :disabled="!can.rename_folder" type="text" list="thesis-subjects" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.publication_year', 'سنة النشر') }}</label>
                            <input v-model="folderInfoForm.publication_year" :disabled="!can.rename_folder" type="text" inputmode="numeric" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.defense_date', 'تاريخ المناقشة') }}</label>
                            <input v-model="folderInfoForm.defense_date" :disabled="!can.rename_folder" type="date" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.language', 'لغة الرسالة') }}</label>
                            <select v-model="folderInfoForm.language" :disabled="!can.rename_folder" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800">
                                <option value="">—</option>
                                <option value="ar">{{ t('folder.lang_ar', 'العربية') }}</option>
                                <option value="en">{{ t('folder.lang_en', 'الإنكليزية') }}</option>
                                <option value="ku">{{ t('folder.lang_ku', 'الكردية') }}</option>
                                <option value="other">{{ t('folder.lang_other', 'أخرى') }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.pages', 'عدد الصفحات') }}</label>
                            <input v-model="folderInfoForm.pages" :disabled="!can.rename_folder" type="number" min="1" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div class="sm:col-span-2 lg:col-span-3">
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.keywords', 'الكلمات المفتاحية') }}</label>
                            <TagInput v-if="can.rename_folder" v-model="folderInfoForm.keywords" multiword :placeholder="t('folder.keywords_ph', 'اكتب كلمة واضغط Enter')" />
                            <p v-else class="text-sm">{{ folderInfoForm.keywords }}</p>
                        </div>
                        <div class="sm:col-span-2 lg:col-span-3">
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.abstract', 'المستخلص') }}</label>
                            <textarea v-model="folderInfoForm.abstract" :disabled="!can.rename_folder" rows="4" dir="auto" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800"></textarea>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.publisher', 'دار النشر') }}</label>
                            <input v-model="folderInfoForm.publisher" :disabled="!can.rename_folder" type="text" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.digital_library', 'المكتبة الرقمية') }}</label>
                            <input v-model="folderInfoForm.digital_library" :disabled="!can.rename_folder" type="text" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <!-- Hidden for now (by request, 2026-11-05); the value is kept and saved as before. -->
                        <div v-if="false">
                            <label class="mb-1 block text-xs font-medium text-gray-500 dark:text-gray-400">{{ t('folder.iqdr_receipt', 'رقم وصل الإيداع في المستودع الرقمي العراقي') }}</label>
                            <input v-model="folderInfoForm.iqdr_receipt" :disabled="!can.rename_folder" type="text" class="w-full rounded-md border-gray-300 text-sm disabled:bg-gray-50 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 dark:disabled:bg-gray-800" />
                        </div>
                        <datalist id="thesis-departments"><option v-for="d in thesisPresets.departments" :key="d" :value="d" /></datalist>
                        <datalist id="thesis-subjects"><option v-for="d in thesisPresets.subjects" :key="d" :value="d" /></datalist>
                    </template>
                    <div v-if="can.rename_folder" class="sm:col-span-2 lg:col-span-3">
                        <button
                            type="submit"
                            :disabled="folderInfoForm.processing"
                            class="rounded-md bg-[var(--accent-600)] px-4 py-1.5 text-sm font-medium text-white hover:bg-[var(--accent-700)] disabled:opacity-50"
                        >
                            {{ t('action.save', 'حفظ') }}
                        </button>
                    </div>
                </form>
            </div>

            <!-- Toolbar -->
            <div class="mb-6 flex flex-wrap items-center gap-3">
                <button
                    v-if="can.new_folder"
                    @click="newFolderModal = true"
                    class="flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                >
                    <FolderPlusIcon class="h-5 w-5" /> {{ t('action.new_folder', 'مجلد جديد') }}
                </button>
                <button
                    v-if="can.upload"
                    @click="fileInput.click()"
                    class="flex items-center gap-2 rounded-lg bg-[var(--accent-600)] px-3 py-2 text-sm font-medium text-white hover:bg-[var(--accent-700)]"
                >
                    <ArrowUpTrayIcon class="h-5 w-5" /> {{ t('action.upload', 'رفع ملفات') }}
                </button>
                <button
                    v-if="can.upload"
                    @click="folderInput.click()"
                    class="flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                >
                    <FolderArrowDownIcon class="h-5 w-5" /> {{ t('action.upload_folder', 'رفع مجلد') }}
                </button>
                <button
                    v-if="can.upload && remoteUploadEnabled"
                    @click="uploadFromUrl"
                    class="flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                >
                    <LinkIcon class="h-5 w-5" /> {{ t('action.upload_remote', 'رفع من رابط') }}
                </button>
                <Dropdown v-if="can.upload && officeEditor" align="right">
                    <template #trigger>
                        <button
                            type="button"
                            class="flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        >
                            <DocumentPlusIcon class="h-5 w-5" /> {{ t('office.new', 'مستند جديد') }}
                        </button>
                    </template>
                    <template #content>
                        <DropdownLink as="button" @click="newDocument('docx')">
                            <span class="me-2 inline-flex h-5 w-5 items-center justify-center rounded bg-blue-600 text-[10px] font-bold text-white">W</span>{{ t('office.new_word', 'مستند Word') }}
                        </DropdownLink>
                        <DropdownLink as="button" @click="newDocument('xlsx')">
                            <span class="me-2 inline-flex h-5 w-5 items-center justify-center rounded bg-emerald-600 text-[10px] font-bold text-white">X</span>{{ t('office.new_excel', 'جدول Excel') }}
                        </DropdownLink>
                        <DropdownLink as="button" @click="newDocument('pptx')">
                            <span class="me-2 inline-flex h-5 w-5 items-center justify-center rounded bg-orange-600 text-[10px] font-bold text-white">P</span>{{ t('office.new_ppt', 'عرض PowerPoint') }}
                        </DropdownLink>
                    </template>
                </Dropdown>
                <button
                    v-if="currentFolder && can.rename_folder && !hasLook"
                    type="button"
                    data-testid="folder-look-open"
                    @click="editCurrentLook"
                    class="flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                >
                    <SwatchIcon class="h-5 w-5" /> {{ t('folder_look.title', 'مظهر المجلد') }}
                </button>
                <input ref="fileInput" data-testid="upload-file-input" type="file" multiple class="hidden" @change="onFilesChosen" />
                <input
                    ref="folderInput"
                    data-testid="upload-folder-input"
                    type="file"
                    webkitdirectory
                    directory
                    multiple
                    class="hidden"
                    @change="onFolderChosen"
                />

                <select
                    :value="filters.sort"
                    @change="changeSort($event.target.value)"
                    class="rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200"
                >
                    <option value="name">{{ t('sort.name', 'ترتيب حسب الاسم') }}</option>
                    <option value="created_at">{{ t('sort.date', 'ترتيب حسب التاريخ') }}</option>
                    <option value="size">{{ t('sort.size', 'ترتيب حسب الحجم') }}</option>
                </select>

                <span class="text-sm text-gray-500 dark:text-gray-400">{{ t('folder.count_summary', ':folders مجلد، :files ملف', { folders: folders.length, files: files.length }) }}</span>

                <div class="flex items-center gap-2" :class="selectionCount ? '' : 'ms-auto'">
                    <button
                        v-if="totalItems"
                        @click="toggleSelectAll"
                        class="flex items-center gap-1.5 rounded-lg border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-100 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700"
                    >
                        <CheckIcon class="h-4 w-4" />
                        {{ allSelected ? t('selection.none', 'إلغاء تحديد الكل') : t('selection.all', 'تحديد الكل') }}
                    </button>
                    <div class="flex overflow-hidden rounded-lg border border-gray-300 dark:border-gray-600">
                        <button
                            @click="setViewMode('grid')"
                            class="p-1.5"
                            :class="!isList ? 'bg-[var(--accent-600)] text-white' : 'text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700'"
                            :title="t('view.grid', 'عرض كبطاقات')"
                        >
                            <Squares2X2Icon class="h-5 w-5" />
                        </button>
                        <button
                            @click="setViewMode('list')"
                            class="p-1.5"
                            :class="isList ? 'bg-[var(--accent-600)] text-white' : 'text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700'"
                            :title="t('view.list', 'عرض كقائمة')"
                        >
                            <ListBulletIcon class="h-5 w-5" />
                        </button>
                    </div>
                </div>

                <div v-if="selectionCount" class="ms-auto flex w-full flex-wrap items-center gap-2 rounded-lg bg-[var(--accent-50)] px-3 py-2 sm:w-auto dark:bg-gray-700">
                    <span class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ t('selection.count', ':count محدد', { count: selectionCount }) }}</span>
                    <button
                        v-if="can.download"
                        @click="downloadSelection"
                        class="flex items-center gap-1 rounded-md bg-[var(--accent-600)] px-2.5 py-1 text-sm text-white hover:opacity-90"
                    >
                        <ArrowDownTrayIcon class="h-4 w-4" /> {{ t('action.download_zip', 'تنزيل كملف مضغوط') }}
                    </button>
                    <button v-if="can.delete || can.delete_folder" @click="deleteSelection" class="rounded-md p-1.5 hover:bg-gray-200 dark:hover:bg-gray-600" :title="t('action.delete', 'حذف')">
                        <TrashIcon class="h-4 w-4 text-red-500" />
                    </button>
                    <button @click="clearSelection" class="text-sm text-gray-500 hover:underline dark:text-gray-400">{{ t('selection.clear', 'إلغاء التحديد') }}</button>
                </div>
            </div>

            <!-- Empty state -->
            <div v-if="!folders.length && !files.length" class="flex flex-col items-center justify-center py-24 text-gray-400">
                <FolderIcon class="h-16 w-16" />
                <p class="mt-3">{{ t('empty.no_files', 'لا توجد ملفات أو مجلدات هنا') }}</p>
            </div>

            <!-- Grid -->
            <div
                v-else
                :class="isList
                    ? 'flex flex-col divide-y divide-gray-100 overflow-visible rounded-xl border border-gray-200 bg-white dark:divide-gray-700 dark:border-gray-700 dark:bg-gray-800'
                    : 'grid grid-cols-2 gap-4 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6'"
            >
                <div
                    v-for="folder in folders"
                    :key="`folder-${folder.id}`"
                    class="group relative flex cursor-pointer [&:has(.dropdown-open)]:z-30"
                    :class="[
                        isList ? 'items-center gap-3 px-3 py-2.5 pe-20' : 'flex-col items-center rounded-xl border px-4 pb-4 pt-10 text-center hover:shadow-md',
                        selected.folders.has(folder.id)
                            ? (isList ? 'bg-[var(--accent-50)] dark:bg-gray-700' : 'border-[var(--accent-500)] bg-[var(--accent-50)] dark:bg-gray-700')
                            : (isList ? 'hover:bg-gray-50 dark:hover:bg-gray-700/50' : 'border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800'),
                        dropTargetFolderId === folder.id ? 'ring-2 ring-[var(--accent-500)]' : '',
                    ]"
                    :draggable="can.move"
                    @click="onItemClick('folder', folder, $event)"
                    @dragstart="onDragStartItem($event, 'folder', folder.id)"
                    @dragend="onDragEndItem"
                    @dragover.prevent="onDragOverDropTarget($event, folder.id)"
                    @dragleave="dropTargetFolderId = undefined"
                    @drop.prevent.stop="onDropOnTarget($event, folder.id)"
                >
                    <button
                        type="button"
                        class="flex h-5 w-5 shrink-0 items-center justify-center rounded border transition"
                        :class="[
                            selected.folders.has(folder.id) ? 'border-[var(--accent-600)] bg-[var(--accent-600)] text-white' : 'border-gray-300 bg-white dark:border-gray-500 dark:bg-gray-800',
                            isList ? '' : 'absolute start-2 top-2',
                        ]"
                        :aria-label="t('selection.select', 'تحديد')"
                        @click.stop="toggleSelect('folders', folder.id)"
                    >
                        <CheckIcon v-if="selected.folders.has(folder.id)" class="h-3.5 w-3.5" />
                    </button>
                    <span
                        v-if="!isList && folderColor(folder)"
                        class="pointer-events-none absolute inset-x-0 top-0 h-1.5 rounded-t-xl"
                        :style="{ background: folderColor(folder) }"
                    />
                    <span v-if="folder.logo_url" class="relative shrink-0" :class="isList ? 'h-7 w-7' : 'h-12 w-12'">
                        <img :src="folder.logo_url" alt="" class="h-full w-full rounded-md object-contain" loading="lazy" />
                    </span>
                    <FolderIcon
                        v-else
                        class="shrink-0"
                        :class="[isList ? 'h-7 w-7' : 'h-12 w-12', folderColor(folder) ? '' : 'text-amber-400']"
                        :style="folderColor(folder) ? { color: folderColor(folder) } : null"
                    />
                    <!-- dir="auto" (2026-11-10, by request): an English name is cut at its end, so its start shows. -->
                    <p class="text-sm font-medium text-gray-700 dark:text-gray-200" :class="isList ? 'min-w-0 flex-1 text-start' : 'mt-2 w-full truncate'" :title="folder.name"><span :class="isList ? 'line-clamp-2 break-words leading-snug' : 'inline-block max-w-full truncate align-bottom'"><bdi>{{ folder.name }}</bdi></span></p>
                    <span v-if="isList" class="hidden shrink-0 text-xs text-gray-400 sm:inline">{{ formatDate(folder.created_at) }}</span>
                    <span
                        v-if="folder.folder_type === 'thesis'"
                        class="mt-1 rounded-full bg-purple-100 px-2 py-0.5 text-[10px] font-medium text-purple-700 dark:bg-purple-900/40 dark:text-purple-300"
                    >
                        {{ t('folder.type_thesis', 'أطروحة') }}
                    </span>

                    <div class="absolute end-2 flex items-center gap-0.5" :class="isList ? 'top-1/2 -translate-y-1/2' : 'top-2'" @click.stop>
                        <SaveButton type="folder" :id="folder.id" />
                        <Dropdown align="right">
                            <template #trigger>
                                <button class="rounded-full p-1 hover:bg-gray-100 dark:hover:bg-gray-700">
                                    <EllipsisVerticalIcon class="h-5 w-5 text-gray-500" />
                                </button>
                            </template>
                            <template #content>
                                <DropdownLink v-if="can.share" as="button" @click="shareTarget = { ...folder, type: 'folder' }">
                                    <ShareIcon class="me-2 inline h-4 w-4" /> {{ t('action.share', 'مشاركة') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.rename_folder" as="button" @click="renameTarget = { ...folder, type: 'folder' }">
                                    <PencilIcon class="me-2 inline h-4 w-4" /> {{ t('action.rename', 'إعادة تسمية') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.rename_folder" as="button" @click="appearanceTarget = folder">
                                    <SwatchIcon class="me-2 inline h-4 w-4" /> {{ t('folder_look.menu', 'المظهر والثيم') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.move" as="button" @click="moveTarget = { ...folder, type: 'folder' }">
                                    <ArrowsRightLeftIcon class="me-2 inline h-4 w-4" /> {{ t('action.move', 'نقل') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.copy" as="button" @click="copyOne('folder', folder.id)">
                                    <DocumentDuplicateIcon class="me-2 inline h-4 w-4" /> {{ t('action.copy', 'نسخ') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.delete_folder" as="button" @click="deleteOne('folder', folder.id)">
                                    <TrashIcon class="me-2 inline h-4 w-4 text-red-500" /> {{ t('action.delete', 'حذف') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.is_admin" as="button" @click="togglePublic(folder)">
                                    <GlobeAltIcon class="me-2 inline h-4 w-4" />
                                    {{ folder.is_public ? t('folder.unpublish', 'إلغاء المشاركة العامة') : t('folder.publish', 'جعله مجلداً عاماً (للزوار)') }}
                                </DropdownLink>
                                <DropdownLink v-if="folder.is_public" as="button" @click="copyPublicLink(folder)">
                                    <LinkIcon class="me-2 inline h-4 w-4" /> {{ t('folder.public_link', 'رابط المجلد العام') }}
                                </DropdownLink>
                            </template>
                        </Dropdown>
                    </div>
                </div>

                <div
                    v-for="file in files"
                    :key="`file-${file.id}`"
                    class="group relative flex cursor-pointer [&:has(.dropdown-open)]:z-30"
                    :class="[
                        isList ? 'items-center gap-3 px-3 py-2.5 pe-20' : 'flex-col items-center rounded-xl border px-4 pb-4 pt-10 text-center hover:shadow-md',
                        selected.files.has(file.id)
                            ? (isList ? 'bg-[var(--accent-50)] dark:bg-gray-700' : 'border-[var(--accent-500)] bg-[var(--accent-50)] dark:bg-gray-700')
                            : (isList ? 'hover:bg-gray-50 dark:hover:bg-gray-700/50' : 'border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800'),
                    ]"
                    :draggable="can.move"
                    @click="onItemClick('file', file, $event)"
                    @dragstart="onDragStartItem($event, 'file', file.id)"
                    @dragend="onDragEndItem"
                >
                    <button
                        type="button"
                        class="z-10 flex h-5 w-5 shrink-0 items-center justify-center rounded border transition"
                        :class="[
                            selected.files.has(file.id) ? 'border-[var(--accent-600)] bg-[var(--accent-600)] text-white' : 'border-gray-300 bg-white dark:border-gray-500 dark:bg-gray-800',
                            isList ? '' : 'absolute start-2 top-2',
                        ]"
                        :aria-label="t('selection.select', 'تحديد')"
                        @click.stop="toggleSelect('files', file.id)"
                    >
                        <CheckIcon v-if="selected.files.has(file.id)" class="h-3.5 w-3.5" />
                    </button>
                    <div class="flex shrink-0 items-center justify-center" :class="isList ? 'h-9 w-9' : 'h-16 w-16'">
                        <FileThumbnail :file="file" :src="route('files.thumbnail', file.id)" :icon-class="isList ? 'h-7 w-7' : 'h-12 w-12'" />
                    </div>
                    <div :class="isList ? 'min-w-0 flex-1 text-start' : 'w-full'">
                        <!-- In the list the name gets two lines and the size moves under it on phones
                             (2026-11-12): beside the size and buttons it was cut to one word. -->
                        <p
                            class="flex gap-1 text-sm font-medium text-gray-700 dark:text-gray-200"
                            :class="isList ? 'items-start' : 'mt-2 w-full items-center justify-center truncate'"
                            :title="file.name"
                        >
                            <DocumentMagnifyingGlassIcon v-if="file.is_indexed" class="mt-0.5 h-3.5 w-3.5 shrink-0 text-gray-400" :title="t('file.indexed', 'مفهرس للبحث داخل المحتوى')" />
                            <span :class="isList ? 'line-clamp-2 break-words leading-snug' : 'truncate'"><bdi>{{ file.name }}</bdi></span>
                        </p>
                        <p v-if="!isList" class="text-xs text-gray-400">{{ file.human_size ?? '' }}</p>
                        <p v-else class="mt-0.5 text-xs text-gray-400 sm:hidden">{{ file.human_size ?? '' }} · {{ formatDate(file.created_at) }}</p>
                        <span
                            v-if="file.archive_rule"
                            class="mt-1 inline-flex max-w-full items-center gap-1 truncate rounded-full px-2 py-0.5 text-[10px] font-medium text-white"
                            :style="{ background: file.archive_rule.color || '#64748b' }"
                            :title="[file.archive_ref && (t('archive.ref', 'العدد') + ': ' + file.archive_ref), file.archive_date].filter(Boolean).join(' · ')"
                        >
                            <TagIcon class="h-3 w-3 shrink-0" /> {{ file.archive_rule.name }}
                        </span>
                        <p v-if="file.content_snippet" class="mt-1 line-clamp-2 w-full text-start text-xs text-gray-500 dark:text-gray-400" dir="auto">
                            {{ file.content_snippet }}
                        </p>
                    </div>
                    <span v-if="isList" class="hidden shrink-0 text-xs text-gray-400 sm:inline">{{ file.human_size ?? '' }}</span>
                    <span v-if="isList" class="hidden w-24 shrink-0 text-xs text-gray-400 sm:inline">{{ formatDate(file.created_at) }}</span>

                    <div class="absolute end-2 flex items-center gap-0.5" :class="isList ? 'top-1/2 -translate-y-1/2' : 'top-2'" @click.stop>
                        <SaveButton type="file" :id="file.id" />
                        <Dropdown align="right">
                            <template #trigger>
                                <button class="rounded-full p-1 hover:bg-gray-100 dark:hover:bg-gray-700">
                                    <EllipsisVerticalIcon class="h-5 w-5 text-gray-500" />
                                </button>
                            </template>
                            <template #content>
                                <DropdownLink v-if="can.download" :href="route('files.download', file.id)">
                                    <ArrowDownTrayIcon class="me-2 inline h-4 w-4" /> {{ t('action.download', 'تنزيل') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.share" as="button" @click="shareTarget = { ...file, type: 'file' }">
                                    <ShareIcon class="me-2 inline h-4 w-4" /> {{ t('action.share', 'مشاركة') }}
                                </DropdownLink>
                                <DropdownLink v-if="(file.extension || '').toLowerCase() === 'pdf'" :href="route('reader.show', file.id)">
                                    <BookOpenIcon class="me-2 inline h-4 w-4" /> {{ t('reader.read', 'قراءة') }}
                                </DropdownLink>
                                <DropdownLink
                                    v-if="['pdf', 'jpg', 'jpeg', 'png', 'webp', 'docx', 'doc', 'xlsx', 'pptx', 'odt'].includes((file.extension || '').toLowerCase())"
                                    :href="route('pdf-tools.index', { 'files[]': file.id })"
                                >
                                    <WrenchScrewdriverIcon class="me-2 inline h-4 w-4" /> {{ t('nav.pdf_tools', 'أدوات PDF') }}
                                </DropdownLink>
                                <DropdownLink v-if="['pdf', 'epub', 'djvu', 'docx'].includes((file.extension || '').toLowerCase())" as="button" @click="coverTarget = file">
                                    <PhotoIcon class="me-2 inline h-4 w-4" /> {{ t('covers.menu', 'غلاف الكتاب…') }}
                                </DropdownLink>
                                <DropdownLink v-if="isOfficeFile(file)" :href="route('office.edit', file.id)">
                                    <PencilSquareIcon class="me-2 inline h-4 w-4" /> {{ t('office.open', 'فتح في المحرر') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.upload && isZipName(file.name)" as="button" :disabled="!!extracting" @click="extractZip(file)">
                                    <ArchiveBoxArrowDownIcon class="me-2 inline h-4 w-4" /> {{ t('zip.extract_here', 'استخراج هنا') }}
                                </DropdownLink>
                                <DropdownLink v-if="isMediaFile(file)" as="button" @click="playlistTarget = { ...file, type: 'file' }">
                                    <QueueListIcon class="me-2 inline h-4 w-4" /> {{ t('action.add_to_playlist', 'إضافة إلى قائمة تشغيل') }}
                                </DropdownLink>
                                <DropdownLink as="button" @click="archiveTarget = file">
                                    <ArchiveBoxIcon class="me-2 inline h-4 w-4" /> {{ t('archive.menu', 'تصنيف الأرشفة…') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.rename" as="button" @click="renameTarget = { ...file, type: 'file' }">
                                    <PencilIcon class="me-2 inline h-4 w-4" /> {{ t('action.rename', 'إعادة تسمية') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.move" as="button" @click="moveTarget = { ...file, type: 'file' }">
                                    <ArrowsRightLeftIcon class="me-2 inline h-4 w-4" /> {{ t('action.move', 'نقل') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.copy" as="button" @click="copyOne('file', file.id)">
                                    <DocumentDuplicateIcon class="me-2 inline h-4 w-4" /> {{ t('action.copy', 'نسخ') }}
                                </DropdownLink>
                                <DropdownLink v-if="can.delete" as="button" @click="deleteOne('file', file.id)">
                                    <TrashIcon class="me-2 inline h-4 w-4 text-red-500" /> {{ t('action.delete', 'حذف') }}
                                </DropdownLink>
                            </template>
                        </Dropdown>
                    </div>
                </div>
            </div>
        </div>

        <!-- Upload progress -->
        <div v-if="uploads.length" data-testid="upload-panel" class="fixed bottom-4 end-4 z-40 w-80 rounded-xl border border-gray-200 bg-white p-4 shadow-lg dark:border-gray-700 dark:bg-gray-800">
            <div class="mb-2 flex items-center justify-between">
                <p class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ t('upload.in_progress', 'جارِ الرفع') }}</p>
                <button @click="clearFinished" class="text-xs text-gray-400 hover:underline">{{ t('upload.clear_finished', 'مسح المكتمل') }}</button>
            </div>
            <div v-for="u in uploads" :key="u.id" class="mb-3 text-xs">
                <div class="flex items-center justify-between text-gray-600 dark:text-gray-300">
                    <span class="min-w-0 flex-1 truncate">{{ u.name }}</span>
                    <span class="ms-2 flex shrink-0 items-center gap-1.5">
                        <span v-if="u.status === 'uploading' || u.status === 'paused'">{{ u.progress }}%</span>
                        <span v-else-if="u.status === 'extracting'" class="text-[var(--accent-600)]">{{ t('zip.extracting_short', 'جارِ الاستخراج…') }}</span>
                        <span v-else-if="u.status === 'done'" class="text-emerald-600 dark:text-emerald-400">{{ t('upload.done', 'تم') }}</span>
                        <span v-else-if="u.status === 'error'" class="text-red-500">{{ t('upload.failed', 'فشل') }}</span>

                        <button v-if="u.status === 'uploading'" @click="pauseUpload(u)" :title="t('upload.pause', 'إيقاف مؤقت')" class="rounded p-0.5 text-gray-400 hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-gray-700 dark:hover:text-gray-200">
                            <PauseIcon class="h-3.5 w-3.5" />
                        </button>
                        <button v-else-if="u.status === 'paused' || u.status === 'error'" @click="resumeUpload(u)" :title="t('upload.resume', 'استئناف')" class="rounded p-0.5 text-[var(--accent-600)] hover:bg-gray-100 dark:hover:bg-gray-700">
                            <PlayIcon class="h-3.5 w-3.5" />
                        </button>
                        <button v-if="u.status !== 'done'" @click="cancelUpload(u)" :title="t('action.cancel', 'إلغاء')" class="rounded p-0.5 text-gray-400 hover:bg-gray-100 hover:text-red-600 dark:hover:bg-gray-700">
                            <XMarkIcon class="h-3.5 w-3.5" />
                        </button>
                    </span>
                </div>
                <p v-if="u.status === 'error'" class="mt-0.5 text-red-500">{{ u.error }}</p>
                <p v-if="u.extracted" class="mt-0.5 text-emerald-600 dark:text-emerald-400">{{ extractSummary(u.extracted) }}</p>
                <p v-if="u.extractError" class="mt-0.5 text-amber-600 dark:text-amber-400">{{ t('zip.kept_as_file', 'لم يُستخرج، وحُفظ كملف مضغوط:') }} {{ u.extractError }}</p>
                <div class="mt-1 h-1.5 rounded-full bg-gray-100 dark:bg-gray-700">
                    <div
                        class="h-full rounded-full bg-[var(--accent-600)] transition-all"
                        :class="{ 'bg-red-500': u.status === 'error', 'bg-gray-400': u.status === 'paused' }"
                        :style="{ width: `${u.progress}%` }"
                    />
                </div>
            </div>
        </div>

        <!-- Zip: unpack on upload, or keep as is -->
        <Modal :show="!!zipChoice" max-width="md" @close="zipChoice = null">
            <div class="p-6" data-testid="zip-choice">
                <div class="flex items-center gap-3">
                    <ArchiveBoxArrowDownIcon class="h-8 w-8 shrink-0 text-[var(--accent-600)]" />
                    <h2 class="text-lg font-semibold text-gray-800 dark:text-gray-100">{{ t('zip.question_title', 'ملف مضغوط') }}</h2>
                </div>
                <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">
                    {{ t('zip.question', 'اخترت :count ملف مضغوط (zip). هل تريد استخراج محتوياته في مجلد بعد الرفع؟', { count: zipChoice?.zipCount ?? 0 }) }}
                </p>
                <div class="mt-5 flex flex-wrap justify-end gap-2">
                    <button type="button" class="rounded-lg px-3 py-2 text-sm text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-700" @click="zipChoice = null">
                        {{ t('action.cancel', 'إلغاء') }}
                    </button>
                    <button type="button" data-testid="zip-keep" class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700" @click="resolveZipChoice(false)">
                        {{ t('zip.upload_only', 'رفع فقط') }}
                    </button>
                    <button type="button" data-testid="zip-extract" class="rounded-lg bg-[var(--accent-600)] px-3 py-2 text-sm font-medium text-white hover:opacity-90" @click="resolveZipChoice(true)">
                        {{ t('zip.upload_extract', 'رفع واستخراج') }}
                    </button>
                </div>
            </div>
        </Modal>

        <!-- Result of «استخراج هنا» -->
        <div
            v-if="extractNotice"
            class="fixed bottom-4 start-4 z-40 flex max-w-sm items-start gap-2 rounded-xl border bg-white p-3 text-sm shadow-lg dark:bg-gray-800"
            :class="extractNotice.ok ? 'border-emerald-200 text-gray-700 dark:border-emerald-800 dark:text-gray-200' : 'border-red-200 text-red-600 dark:border-red-800'"
        >
            <ArrowPathIcon v-if="extracting" class="mt-0.5 h-4 w-4 shrink-0 animate-spin" />
            <span class="flex-1">{{ extractNotice.text }}</span>
            <button v-if="!extracting" class="text-gray-400 hover:text-gray-600" @click="extractNotice = null"><XMarkIcon class="h-4 w-4" /></button>
        </div>

        <FolderAppearanceModal :show="!!appearanceTarget" :folder="appearanceTarget" @close="appearanceTarget = null" />

        <!-- Archive category of one file -->
        <Modal :show="!!archiveTarget" max-width="md" @close="archiveTarget = null">
            <div v-if="archiveTarget" class="p-5" data-testid="archive-choice">
                <h2 class="text-lg font-semibold text-gray-800 dark:text-gray-100">{{ t('archive.menu_title', 'تصنيف الأرشفة') }}</h2>
                <p class="mt-1 truncate text-sm text-gray-500"><bdi>{{ archiveTarget.name }}</bdi></p>
                <p v-if="archiveTarget.archive_ref || archiveTarget.archive_date" class="mt-1 text-xs text-gray-500">
                    <span v-if="archiveTarget.archive_ref">{{ t('archive.ref', 'العدد') }}: <bdi>{{ archiveTarget.archive_ref }}</bdi></span>
                    <span v-if="archiveTarget.archive_ref && archiveTarget.archive_date"> · </span>
                    <span v-if="archiveTarget.archive_date">{{ t('archive.date', 'التاريخ') }}: {{ archiveTarget.archive_date }}</span>
                </p>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button
                        v-for="r in archiveRules"
                        :key="r.id"
                        type="button"
                        :disabled="archiveSaving"
                        class="flex items-center gap-1.5 rounded-full border px-3 py-1 text-sm"
                        :class="archiveTarget.archive_rule_id === r.id ? 'border-transparent text-white' : 'border-gray-300 text-gray-700 dark:border-gray-600 dark:text-gray-200'"
                        :style="archiveTarget.archive_rule_id === r.id ? { background: r.color || '#64748b' } : null"
                        @click="setArchive(archiveTarget, { rule_id: r.id })"
                    >
                        <span class="h-2.5 w-2.5 rounded-full" :style="{ background: r.color || '#64748b' }" /> {{ r.name }}
                    </button>
                </div>
                <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-gray-100 pt-3 text-sm dark:border-gray-700">
                    <button type="button" :disabled="archiveSaving" class="text-[var(--accent-600)] hover:underline" @click="setArchive(archiveTarget, { auto: true })">
                        {{ t('archive.auto', 'تصنيف تلقائي حسب النص') }}
                    </button>
                    <button type="button" :disabled="archiveSaving" class="text-gray-500 hover:underline" @click="setArchive(archiveTarget, { rule_id: null })">
                        {{ t('archive.none', 'بلا تصنيف') }}
                    </button>
                    <a :href="route('archive.index')" class="ms-auto text-gray-500 hover:underline">{{ t('archive.open', 'فتح الأرشيف') }}</a>
                </div>
            </div>
        </Modal>

        <NewFolderModal :show="newFolderModal" :parent-id="currentFolder?.id ?? null" @close="newFolderModal = false" />
        <RenameModal :show="!!renameTarget" :item="renameTarget" @close="renameTarget = null" />
        <MoveModal :show="!!moveTarget" :item="moveTarget" @close="moveTarget = null" />
        <ShareModal :show="!!shareTarget" :item="shareTarget" @close="shareTarget = null" />
        <AddToPlaylistModal :show="!!playlistTarget" :item="playlistTarget" @close="playlistTarget = null" />
        <CoverPicker v-if="coverTarget" :file="coverTarget" @close="coverTarget = null" @changed="router.reload({ preserveScroll: true })" />
        <PreviewModal :show="!!previewFile" :file="previewFile" :files="props.files" @close="previewFile = null" @change="previewFile = $event" />
    </AppLayout>
</template>
