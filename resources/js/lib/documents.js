/** Employee documents: the kinds and file types of app/Models/EmployeeDocument.php, and the size EmployeeController takes; change both. */
const option = (value, label) => ({ value, label });

export const DOCUMENT_CATEGORIES = [
    option('contract', 'Contract'),
    option('national_id', 'National ID'),
    option('passport', 'Passport'),
    option('visa', 'Visa'),
    option('certificate', 'Certificate'),
    option('medical', 'Medical'),
    option('resignation', 'Resignation letter'),
    option('termination', 'Termination letter'),
    option('visa_cancellation', 'Visa cancellation'),
    option('settlement', 'Final settlement'),
    option('cv', 'CV'),
    option('other', 'Other'),
];

export const categoryLabel = (value) => DOCUMENT_CATEGORIES.find((item) => item.value === value)?.label || '';

const MAX_BYTES = 10 * 1024 * 1024;
const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx'];
const PICTURES = ['jpg', 'jpeg', 'png', 'webp'];

/** Extension => largest size, as `refusal` in lib/uploads.js reads it. */
export const DOCUMENT_TYPES = Object.fromEntries(EXTENSIONS.map((extension) => [extension, MAX_BYTES]));
export const DOCUMENT_ACCEPT = EXTENSIONS.map((extension) => `.${extension}`).join(',');
export const DOCUMENT_SUPPORTED = 'Use a PDF, photo, Word or Excel file.';

/** How many are added in one go: each is a request, and the server counts them. */
export const MOST_AT_ONCE = 20;

export const isPicture = (extension) => PICTURES.includes(extension);

/** What a file is called until the person says otherwise: its own name without the ending. */
export const nameOf = (fileName) => fileName.replace(/\.[^.]+$/, '').slice(0, 120);

/** For `ui.openMediaPreview`. `private` keeps it out of the cache that chat files use. */
export function documentPreview(base, item) {
    return {
        private: true,
        path: `${base}/documents/${item.id}`,
        name: item.name.toLowerCase().endsWith(`.${item.extension}`) ? item.name : `${item.name}.${item.extension}`,
        extension: item.extension,
        kind: isPicture(item.extension) ? 'image' : 'file',
    };
}
