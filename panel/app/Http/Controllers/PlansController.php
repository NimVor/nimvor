<?php

declare(strict_types=1);

namespace NimVor\Http\Controllers;

use NimVor\Http\Request;
use NimVor\Http\Response;
use NimVor\Http\Session\SessionInterface;
use NimVor\Services\PlanService;
use NimVor\Support\UserFacingException;
use NimVor\Support\ValidationException;
use NimVor\View\View;

final class PlansController extends Controller
{
    public function __construct(
        View $view,
        SessionInterface $session,
        private readonly PlanService $plans,
        private readonly \NimVor\Services\FeatureService $features,
        private readonly \NimVor\Services\FfmpegService $ffmpeg,
        private readonly \NimVor\Services\ResourceLimitService $limits,
        private readonly \NimVor\Services\BandwidthLimitService $bandwidth,
        private readonly \NimVor\Services\DiskQuotaService $quotas,
        private readonly \NimVor\Services\ContainerCatalogPolicy $containers,
    ) {
        parent::__construct($view, $session);
    }

    public function index(Request $request): Response
    {
        $edit = (int) $request->query('edit', 0);
        $plans = $this->plans->visible($this->user($request));
        $allocations = [];
        $offered = [];
        $policies = [];
        if ($this->allocatesContainers($request)) {
            $allocations = array_column($this->containers->plans(), null, 'id');
            $offered = array_values(array_filter(\NimVor\Services\ContainerTemplateCatalog::search('', ''), static fn (array $t): bool => !isset(\NimVor\Services\ContainerTemplateCatalog::NOT_FOR_ACCOUNTS[$t['slug']])));
            $policies = $this->containers->all();
        }
        return $this->render('plans/index', [
            'containerPlans' => $allocations, 'containerApps' => $offered, 'containerPolicies' => $policies,
            'plans' => $plans,
            'edit' => $edit > 0 ? $this->plans->find($this->user($request), $edit) : null,
            'featureLists' => \NimVor\Hosting\Scope::isAll($this->user($request)) ? $this->features->lists() : $this->features->listsForReseller(array_map('intval', array_filter(array_column($plans, 'feature_list_id')))),
        ]);
    }

    public function store(Request $request): Response
    {
        $id = (int) $request->input('plan_id', 0);
        // The Container hosting tab, for administrators who may allocate containers.
        $allocation = null;
        if ($request->string('container_section') === '1' && $this->allocatesContainers($request)) {
            $allocation = [];
            foreach (['max_containers', 'max_running_containers', 'container_cpu_percent', 'container_memory_mb', 'container_storage_mb', 'max_container_domains', 'container_backup_mb', 'container_updates'] as $k) {
                $allocation[$k] = trim($request->string($k));
            }
            if ($request->string('container_enabled') !== '1') {
                $allocation['max_containers'] = '0';
            }
        }
        try {
            if ($allocation !== null) {
                // Checked before anything is saved, so a plan is never half saved.
                \NimVor\Services\ContainerCatalogPolicy::planValues($allocation);
                if ($request->string('container_enabled') === '1' && ((int) $allocation['max_containers'] < 1 || (int) $allocation['container_memory_mb'] < 1)) {
                    throw new ValidationException(['container_memory_mb' => 'Container hosting needs at least one container and some memory.']);
                }
            }
            $saved = $this->plans->save($this->user($request), $id > 0 ? $id : null, $request->all());
            if ($allocation !== null) {
                $this->containers->savePlan($saved, $allocation, array_values((array) $request->input('apps', [])), $this->userId($request));
            }
        } catch (ValidationException $e) {
            return $this->backWithErrors('/plans' . ($id > 0 ? '?edit=' . $id : ''), $e, $request->all());
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/plans', $e);
        }
        // FFmpeg access follows the plan at once (else the scheduler does).
        try {
            $this->ffmpeg->reconcile();
        } catch (\NimVor\Agent\AgentException) {
        }
        // Monthly bandwidth blocks and disk quotas follow the new limits at once.
        try {
            $this->bandwidth->reconcile();
        } catch (\Throwable) {
        }
        try {
            $this->quotas->reconcile();
        } catch (\Throwable) {
        }
        // Containers is a feature a list has to turn on; an allocation alone shows accounts nothing.
        $note = '';
        if ($allocation !== null && (int) $allocation['max_containers'] > 0 && !$this->containers->planShowsContainers($saved)) {
            $note = ' Its accounts will not see Containers yet: choose a feature list that includes Containers for this plan.';
        }
        // Resource limits apply to the plan's accounts at once.
        try {
            $changed = $this->limits->reconcile();
        } catch (\NimVor\Agent\AgentException $e) {
            return $this->redirectWithFailure('/plans', new UserFacingException('Plan saved, but its resource limits were not applied: ' . $e->getMessage() . $note, '', 'They are applied again by the scheduler within minutes; check the agent.'));
        }
        return $this->redirectWithSuccess('/plans', 'Plan saved.' . $note . ' Limits apply to new websites, databases, cron jobs and workers' . ($changed !== [] ? '; resource limits applied to ' . count($changed) . ' account(s)' : '') . '.');
    }

    private function allocatesContainers(Request $request): bool
    {
        return \NimVor\Hosting\Scope::isAll($this->user($request)) && $this->view->can(\NimVor\Security\Permissions::CONTAINERS_MANAGE);
    }

    public function destroy(Request $request, string $id): Response
    {
        try {
            $this->plans->delete($this->user($request), (int) $id);
        } catch (UserFacingException $e) {
            return $this->redirectWithFailure('/plans', $e);
        }
        return $this->redirectWithSuccess('/plans', 'Plan deleted.');
    }
}
