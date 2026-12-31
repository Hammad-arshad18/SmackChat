import { createApp } from 'vue';
import { createPinia } from 'pinia';
import PrimeVue from 'primevue/config';
import ConfirmationService from 'primevue/confirmationservice';
import 'dynaura/styles-no-font.css';
import Tooltip from 'primevue/tooltip';

import Accordion from 'primevue/accordion';
import AccordionContent from 'primevue/accordioncontent';
import AccordionHeader from 'primevue/accordionheader';
import AccordionPanel from 'primevue/accordionpanel';
import Avatar from 'primevue/avatar';
import AvatarGroup from 'primevue/avatargroup';
import Badge from 'primevue/badge';
import Button from 'primevue/button';
import Card from 'primevue/card';
import Checkbox from 'primevue/checkbox';
import Chip from 'primevue/chip';
import Column from 'primevue/column';
import CommandMenu from 'primevue/commandmenu';
import ConfirmDialog from 'primevue/confirmdialog';
import DataTable from 'primevue/datatable';
import DatePicker from 'primevue/datepicker';
import Dialog from 'primevue/dialog';
import Divider from 'primevue/divider';
import Drawer from 'primevue/drawer';
import FloatLabel from 'primevue/floatlabel';
import IconField from 'primevue/iconfield';
import InputIcon from 'primevue/inputicon';
import InputNumber from 'primevue/inputnumber';
import InputOtp from 'primevue/inputotp';
import InputText from 'primevue/inputtext';
import Menu from 'primevue/menu';
import Message from 'primevue/message';
import MultiSelect from 'primevue/multiselect';
import OverlayBadge from 'primevue/overlaybadge';
import Password from 'primevue/password';
import Popover from 'primevue/popover';
import ProgressBar from 'primevue/progressbar';
import ScrollPanel from 'primevue/scrollpanel';
import Select from 'primevue/select';
import SelectButton from 'primevue/selectbutton';
import Skeleton from 'primevue/skeleton';
import Tab from 'primevue/tab';
import TabList from 'primevue/tablist';
import TabPanel from 'primevue/tabpanel';
import TabPanels from 'primevue/tabpanels';
import Tabs from 'primevue/tabs';
import Tag from 'primevue/tag';
import Textarea from 'primevue/textarea';
import ToggleButton from 'primevue/togglebutton';
import ToggleSwitch from 'primevue/toggleswitch';
import Toolbar from 'primevue/toolbar';
import 'primeicons/primeicons.css';
import '../css/v2/tokens.css';
import '../css/v2/bits.css';

import DateField from './components/DateField.vue';
import PersonAvatar from './components/PersonAvatar.vue';
import App from './App.vue';
import { registerWorker } from './push';
import router from './router';
import { SmackPreset } from './theme';
import { useUiStore } from './stores/ui';

const pinia = createPinia();
const app = createApp(App);

app.use(pinia);
app.use(router);
app.use(PrimeVue, {
    license: import.meta.env.VITE_PRIMEVUE_LICENSE_KEY || undefined,
    ripple: true,
    theme: {
        preset: SmackPreset,
        options: {
            darkModeSelector: '.app-dark',
            cssLayer: false,
        },
    },
});
app.use(ConfirmationService);

const components = {
    Accordion,
    AccordionContent,
    AccordionHeader,
    AccordionPanel,
    Avatar,
    AvatarGroup,
    Badge,
    Button,
    Card,
    Checkbox,
    Chip,
    Column,
    CommandMenu,
    ConfirmDialog,
    DataTable,
    DateField,
    DatePicker,
    Dialog,
    Divider,
    Drawer,
    FloatLabel,
    IconField,
    InputIcon,
    InputNumber,
    InputOtp,
    InputText,
    Menu,
    Message,
    MultiSelect,
    OverlayBadge,
    Password,
    PersonAvatar,
    Popover,
    ProgressBar,
    ScrollPanel,
    Select,
    SelectButton,
    Skeleton,
    Tab,
    TabList,
    TabPanel,
    TabPanels,
    Tabs,
    Tag,
    Textarea,
    ToggleButton,
    ToggleSwitch,
    Toolbar,
};

Object.entries(components).forEach(([name, component]) => app.component(name, component));
app.directive('tooltip', Tooltip);

const ui = useUiStore(pinia);
ui.applyTheme();
const scheme = window.matchMedia?.('(prefers-color-scheme: dark)');
scheme?.addEventListener?.('change', () => {
    if (ui.theme === 'system') {
        ui.applyTheme();
    }
});

const stillness = window.matchMedia?.('(prefers-reduced-motion: reduce)');
stillness?.addEventListener?.('change', (event) => ui.setDeviceStill(event.matches));

app.mount('#app');

function openFromNotification(target) {
    const url = new URL(target, window.location.origin);
    const dest = `${url.pathname}${url.search}${url.hash}`;

    if (router.currentRoute.value.fullPath === dest) {
        router.replace(dest).catch(() => {});
        return;
    }

    router.push(dest).catch(() => {});
}

window.addEventListener('smack-open', (event) => {
    if (event.detail?.url) {
        openFromNotification(event.detail.url);
    }
});

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        registerWorker();
    });
    navigator.serviceWorker.addEventListener('message', (event) => {
        if (event.data?.type === 'navigate' && event.data.url) {
            openFromNotification(event.data.url);
        }
    });
}
