<?php

declare(strict_types=1);

namespace CrewWeaver\Views\Components;
?>
<a class="<?= ($exportInMenu ?? false) ? 'dropdown-item' : 'btn btn-outline-secondary text-nowrap' ?>" href="/api/projects/<?= (int) $exportProjectId ?>/export">
    <i class="bi bi-download me-2" aria-hidden="true"></i>Export ZIP
</a>
