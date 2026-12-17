// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
