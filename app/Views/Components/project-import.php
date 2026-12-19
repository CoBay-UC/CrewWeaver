<?php

declare(strict_types=1);

namespace CrewWeaver\Views\Components;
?>
<div class="modal fade" id="projectImport" tabindex="-1" aria-labelledby="projectImportTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" data-project-import enctype="multipart/form-data">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="projectImportTitle">Import project</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Import a CrewWeaver project ZIP as a new project in <strong><?= htmlspecialchars($importScopeName, ENT_QUOTES, 'UTF-8') ?></strong>.</p>
                <input type="hidden" name="team_id" value="<?= $importTeamId ?>">
                <input type="hidden" name="sub_team_id" value="<?= $importSubTeamId ?>">
                <label class="form-label" for="projectImportArchive">Project ZIP</label>
                <input class="form-control" id="projectImportArchive" type="file" name="archive" accept=".zip,application/zip" required>
                <p class="alert alert-danger mt-3 mb-0" data-import-error role="alert" hidden></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Import project</button>
            </div>
        </form>
    </div>
</div>
