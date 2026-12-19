import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createRequire} from 'node:module';

const require = createRequire(import.meta.url);
const {chromium} = require(process.env.CREWWEAVER_PLAYWRIGHT_PATH || 'playwright-core');
const source = process.env.CREWWEAVER_TEST_URL;
const destination = process.env.CREWWEAVER_TRANSFER_DESTINATION_URL;
const reader = process.env.CREWWEAVER_TRANSFER_READER_URL;
for (const url of [source, destination, reader]) {
    assert.ok(url && new URL(url).hostname === '127.0.0.1', 'Use isolated loopback deployments with development fixtures.');
}
const browser = await chromium.launch({
    executablePath: process.env.CREWWEAVER_BROWSER_PATH || undefined,
    headless: true,
});

async function data(response) {
    if (!response.ok()) assert.fail(await response.text());
    return (await response.json()).data;
}

async function csrf(page) {
    return {'X-CSRF-Token': await page.locator('meta[name="csrf-token"]').getAttribute('content')};
}

try {
    const sourcePage = await browser.newPage();
    for (const path of ['/boards/project/1', '/gantt/project/1', '/calendar/project/1']) {
        await sourcePage.goto(source + path);
        const exportLink = sourcePage.getByRole('link', {name: 'Export ZIP'});
        assert.equal(await exportLink.isVisible(), true, `Export ZIP should be visible on ${path}`);
        assert.equal(await exportLink.getAttribute('href'), '/api/projects/1/export');
    }
    await sourcePage.setViewportSize({width: 390, height: 824});
    await sourcePage.goto(source + '/archive');
    const archivedLink = sourcePage.getByRole('row').filter({hasText: 'Legacy Controller'}).getByRole('link', {name: 'Export ZIP'});
    assert.equal(await archivedLink.isVisible(), true);
    assert.equal(await archivedLink.getAttribute('href'), '/api/projects/3/export');
    const archiveButtonBounds = await archivedLink.boundingBox();
    assert.ok(archiveButtonBounds.x + archiveButtonBounds.width <= sourcePage.viewportSize().width);
    await sourcePage.setViewportSize({width: 1280, height: 720});
    await sourcePage.goto(source + '/teams/2');
    assert.equal(await sourcePage.getByRole('button', {name: 'Import project'}).isVisible(), true);
    await sourcePage.goto(source + '/projects/1');
    const bytes = Buffer.from('Project transfer fixture with non-ASCII content.\nÉbauche\n', 'utf8');
    const filename = `prototype notes ${Date.now()}.txt`;
    await data(await sourcePage.request.post(source + '/api/tasks/2/attachments', {
        headers: await csrf(sourcePage),
        multipart: {file: {name: filename, mimeType: 'text/plain', buffer: bytes}},
    }));
    const projectOptions = sourcePage.getByRole('button', {name: 'Project Options', exact: true});
    const exportLink = sourcePage.getByRole('link', {name: 'Export ZIP'});
    assert.equal(await projectOptions.getAttribute('aria-expanded'), 'false');
    assert.equal(await exportLink.isVisible(), false);
    await projectOptions.press('ArrowDown');
    assert.equal(await projectOptions.getAttribute('aria-expanded'), 'true');
    assert.equal(await exportLink.evaluate(link => link === document.activeElement), true);
    assert.equal(await exportLink.getAttribute('href'), '/api/projects/1/export');
    assert.deepEqual((await sourcePage.locator('#project-options-menu .dropdown-item').allTextContents()).map(text => text.trim()),
        ['Export ZIP', 'Copy', 'Archive', 'Delete project']);
    const downloadPromise = sourcePage.waitForEvent('download');
    await exportLink.click();
    const download = await downloadPromise;
    assert.match(download.suggestedFilename(), /\.zip$/);
    const archive = {name: download.suggestedFilename(), mimeType: 'application/zip', buffer: await readFile(await download.path())};

    const destinationPage = await browser.newPage({viewport: {width: 390, height: 824}});
    await destinationPage.goto(destination + '/sub-teams/3');
    const multipart = {team_id: '2', sub_team_id: '3', archive};
    const importUrl = destination + '/api/projects/import';
    const missingToken = await destinationPage.request.post(importUrl, {multipart});
    assert.equal(missingToken.ok(), false);
    assert.match((await missingToken.json()).message, /CSRF token validation failed/);
    assert.equal((await destinationPage.request.post(importUrl, {
        headers: await csrf(destinationPage), multipart: {...multipart, team_id: '1'},
    })).status(), 422);

    const launchDialog = destinationPage.getByRole('button', {name: 'Import project'});
    await launchDialog.click();
    const dialog = destinationPage.getByRole('dialog', {name: 'Import project'});
    await dialog.getByLabel('Project ZIP').setInputFiles({...archive, buffer: Buffer.from('Invalid ZIP')});
    await dialog.getByRole('button', {name: 'Import project'}).click();
    assert.match(await dialog.getByRole('alert').innerText(), /not a readable ZIP/);
    await dialog.getByLabel('Project ZIP').setInputFiles(archive);
    const importedResponse = destinationPage.waitForResponse(response =>
        response.url() === importUrl && response.request().method() === 'POST');
    await dialog.getByRole('button', {name: 'Import project'}).click();
    assert.equal((await importedResponse).status(), 201);
    await destinationPage.waitForURL(url => /^\/projects\/\d+$/.test(url.pathname));
    const importedId = Number(new URL(destinationPage.url()).pathname.split('/').pop());
    assert.notEqual(importedId, 1);
    const project = await data(await destinationPage.request.get(destination + '/api/projects/' + importedId));
    assert.equal(project.title, 'Atlas Prototype');
    assert.equal(Number(project.team_id), 2);
    assert.equal(Number(project.sub_team_id), 3);
    assert.equal(project.lead_user_id, null);
    const taskButton = destinationPage.getByRole('button', {name: /Mechanical design/});
    const taskId = await taskButton.getAttribute('data-task-open');
    assert.notEqual(Number(taskId), 2);
    const task = await data(await destinationPage.request.get(destination + '/api/tasks/' + taskId));
    assert.equal(task.owner_user_id, null);
    assert.equal(task.members.length, 0);
    assert.equal(task.status, 'In-Progress');
    assert.equal(task.comments[0].body, 'Initial geometry is ready for cross-team feedback.');
    assert.deepEqual(task.milestones.map(milestone => milestone.title), ['Concept geometry', 'Detailed design']);
    assert.ok(task.dependencies.some(edge => Number(edge.successor_task_id) === Number(taskId) && Number(edge.predecessor_task_id) > 6));
    const attachment = task.attachments.find(item => item.original_name === filename);
    assert.ok(attachment, 'The imported task contains the uploaded file.');
    const file = await destinationPage.request.get(destination + '/files/' + attachment.id + '/download');
    assert.equal(file.status(), 200);
    assert.deepEqual(await file.body(), bytes);

    await sourcePage.goto(source + '/projects/3');
    await projectOptions.click();
    assert.deepEqual((await sourcePage.locator('#project-options-menu .dropdown-item').allTextContents()).map(text => text.trim()),
        ['Export ZIP', 'Copy', 'Restore', 'Delete project']);
    const archivedZip = await sourcePage.request.get(source + '/api/projects/3/export');
    assert.equal(archivedZip.status(), 200);
    const archived = await data(await destinationPage.request.post(importUrl, {
        headers: await csrf(destinationPage),
        multipart: {team_id: '2', archive: {...archive, buffer: await archivedZip.body()}},
    }));
    const historical = await data(await destinationPage.request.get(destination + '/api/projects/' + archived.id));
    assert.equal(historical.sub_team_id, null);
    assert.equal(Number(historical.is_archived), 1);
    assert.equal(historical.actual_completion, '2026-07-15');

    const readerPage = await browser.newPage();
    await readerPage.goto(reader + '/projects/1');
    await readerPage.getByRole('button', {name: 'Project Options', exact: true}).click();
    assert.equal(await readerPage.getByRole('link', {name: 'Export ZIP'}).isVisible(), true);
    assert.equal(await readerPage.locator('#project-options-menu .dropdown-item').count(), 1);
    assert.equal((await readerPage.request.get(reader + '/api/projects/1/export')).status(), 200);
    assert.equal((await readerPage.request.post(reader + '/api/projects/import', {
        headers: await csrf(readerPage), multipart,
    })).status(), 403);

    console.log('Project ZIP browser checks passed across two databases and two upload stores.');
} finally {
    await browser.close();
}
