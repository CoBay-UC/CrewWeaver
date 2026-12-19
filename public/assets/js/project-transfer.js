import {api} from './api.js';

const form = document.querySelector('[data-project-import]');

if (form) {
    const modal = form.closest('.modal');
    const error = form.querySelector('[data-import-error]');
    const submit = form.querySelector('[type=submit]');
    modal.addEventListener('hide.bs.modal', event => {
        if (submit.disabled) event.preventDefault();
    });
    modal.addEventListener('hidden.bs.modal', () => {
        form.reset();
        error.hidden = true;
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        submit.disabled = true;
        submit.textContent = 'Importing…';
        error.hidden = true;
        try {
            const project = await api('/api/projects/import', {method: 'POST', body: new FormData(form)});
            window.location.assign(`/projects/${project.id}`);
        } catch (failure) {
            error.textContent = failure.message;
            error.hidden = false;
            submit.disabled = false;
            submit.textContent = 'Import project';
        }
    });
}
