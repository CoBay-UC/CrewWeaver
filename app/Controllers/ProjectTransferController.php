<?php

declare(strict_types=1);

namespace CrewWeaver\Controllers;

use CrewWeaver\Authentication\AuthenticationService;
use CrewWeaver\Authorization\AuthorizationService;
use CrewWeaver\Core\FileDownloadResponse;
use CrewWeaver\Core\Request;
use CrewWeaver\Core\Response;
use CrewWeaver\Models\TeamRepository;
use CrewWeaver\Storage\ProjectPackage;
use DomainException;

class ProjectTransferController
{
    /* ============================================================
     * PROTECTED VARIABLES
     * ============================================================ */
    protected ProjectPackage $_packages;
    protected TeamRepository $_teams;
    protected AuthenticationService $_authentication;
    protected AuthorizationService $_authorization;

    /* ============================================================
     * PUBLIC VARIABLES
     * ============================================================ */

    /* ============================================================
     * MAGIC METHODS
     * ============================================================ */
    public function __construct(ProjectPackage $packages, TeamRepository $teams, AuthenticationService $authentication, AuthorizationService $authorization)
    {
        $this->_packages = $packages;
        $this->_teams = $teams;
        $this->_authentication = $authentication;
        $this->_authorization = $authorization;
    }

    /* ============================================================
     * PROTECTED METHODS
     * ============================================================ */

    /* ============================================================
     * PUBLIC METHODS
     * ============================================================ */
    public function export(Request $request): Response
    {
        if (!$this->_authorization->can('read_organization', $this->_authentication->currentUser())) {
            return Response::error('Forbidden.', 403);
        }
        $id = (int) $request->parameter('id');
        try {
            $path = $this->_packages->export($id);
            return $path === null
                ? Response::error('Project not found.', 404)
                : new FileDownloadResponse($path, "crewweaver-project-{$id}.zip", 'application/zip');
        } catch (DomainException $exception) {
            return Response::error($exception->getMessage(), 409);
        }
    }

    public function import(Request $request): Response
    {
        $teamId = filter_var($request->input('team_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $subTeamId = filter_var($request->input('sub_team_id', '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($teamId === false || $subTeamId === false) {
            return Response::error('Choose a valid destination team or sub-team.', 422);
        }
        $scope = ['team_id' => $teamId, 'sub_team_id' => $subTeamId ?: null];
        $user = $this->_authentication->currentUser();
        if ($user === null || !$this->_authorization->can('manage_project', $user, $scope)) {
            return Response::error('Forbidden.', 403);
        }
        $team = $this->_teams->find($teamId);
        $subTeam = $subTeamId === 0 ? null : $this->_teams->findSubTeam($subTeamId);
        if (!$team || ($subTeamId !== 0 && ($subTeam === null || (int) $subTeam['team_id'] !== $teamId))) {
            return Response::error('The destination team or sub-team does not exist.', 422);
        }
        $upload = $request->file('archive');
        $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return Response::error('The ZIP exceeds the server upload limit.', 413);
        }
        if ($uploadError !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
            return Response::error('Select a CrewWeaver project ZIP to upload.', 422);
        }
        try {
            $id = $this->_packages->import($upload['tmp_name'], $scope, $user->id(), $request->ip());
            return Response::success('Project imported successfully.', ['id' => $id], 201);
        } catch (DomainException $exception) {
            return Response::error($exception->getMessage(), 422);
        }
    }
}
