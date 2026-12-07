<?php

namespace APP\plugins\generic\plauditPreEndorsement\classes\api\v1;

use APP\core\Application;
use APP\submission\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as IlluminateRequest;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use PKP\core\PKPBaseController;
use PKP\core\PKPRequest;
use PKP\plugins\PluginRegistry;
use PKP\security\authorization\ContextAccessPolicy;
use PKP\security\authorization\StageRolePolicy;
use PKP\security\authorization\SubmissionAccessPolicy;
use PKP\security\authorization\UserRolesRequiredPolicy;
use PKP\security\Role;
use APP\plugins\generic\plauditPreEndorsement\classes\facades\Repo;
use APP\plugins\generic\plauditPreEndorsement\classes\endorsement\Endorsement;
use APP\plugins\generic\plauditPreEndorsement\classes\EndorsementService;

class EndorsementController extends PKPBaseController
{
    private const EDITORIAL_ROLES = [
        Role::ROLE_ID_SITE_ADMIN,
        Role::ROLE_ID_MANAGER,
        Role::ROLE_ID_SUB_EDITOR,
        Role::ROLE_ID_ASSISTANT,
    ];

    /**
     * Roles that must be assigned to the submission stage to send an
     * endorsement to Plaudit; managers and site admins are also accepted
     * by the core StageRolePolicy through their context role.
     */
    private const SENDING_STAGE_ROLES = [
        Role::ROLE_ID_MANAGER,
        Role::ROLE_ID_SUB_EDITOR,
        Role::ROLE_ID_ASSISTANT,
    ];

    public function getHandlerPath(): string
    {
        return 'endorsements';
    }

    public function getRouteGroupMiddleware(): array
    {
        return [
            'has.user',
            'has.context',
        ];
    }

    /**
     * The role authorizer of each route also defines the operations granted
     * to each role in the core SubmissionAccessPolicy: authors may manage
     * the endorsements of their submissions, but only editorial roles may
     * send an endorsement to Plaudit.
     */
    public function getGroupRoutes(): void
    {
        Route::middleware([
            self::roleAuthorizer(array_merge(self::EDITORIAL_ROLES, [Role::ROLE_ID_AUTHOR])),
        ])->group(function () {
            Route::get('{submissionId}', $this->getEndorsements(...))
                ->name('endorsements.getMany')
                ->whereNumber('submissionId');

            Route::post('{submissionId}', $this->addEndorsement(...))
                ->name('endorsements.add')
                ->whereNumber('submissionId');

            Route::put('{submissionId}/{endorsementId}', $this->editEndorsement(...))
                ->name('endorsements.edit')
                ->whereNumber(['submissionId', 'endorsementId']);

            Route::delete('{submissionId}/{endorsementId}', $this->deleteEndorsement(...))
                ->name('endorsements.delete')
                ->whereNumber(['submissionId', 'endorsementId']);
        });

        Route::middleware([
            self::roleAuthorizer(self::EDITORIAL_ROLES),
        ])->group(function () {
            Route::post('{submissionId}/{endorsementId}/send', $this->sendEndorsement(...))
                ->name('endorsements.send')
                ->whereNumber(['submissionId', 'endorsementId']);
        });
    }

    public function authorize(PKPRequest $request, array &$args, array $roleAssignments): bool
    {
        $this->addPolicy(new UserRolesRequiredPolicy($request), true);
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        $this->addPolicy(new SubmissionAccessPolicy($request, $args, $roleAssignments));

        // SubmissionAccessPolicy accepts a sub editor or assistant with any
        // assignment in the submission, including an author assignment; sending
        // to Plaudit also requires an editorial role in the submission stage.
        $illuminateRequest = $args[0] ?? null;
        $actionName = static::getRouteActionName($illuminateRequest instanceof IlluminateRequest ? $illuminateRequest : null);
        if ($actionName === 'sendEndorsement') {
            $this->addPolicy(new StageRolePolicy(self::SENDING_STAGE_ROLES));
        }

        return parent::authorize($request, $args, $roleAssignments);
    }

    public function getEndorsements(IlluminateRequest $request): JsonResponse
    {
        $submission = $this->getAuthorizedSubmission();

        $publicationIds = $this->collectPublicationIds($submission);

        $endorsements = Repo::endorsement()->getCollector()
            ->filterByContextIds([$this->getContextId()])
            ->filterByPublicationIds($publicationIds)
            ->getMany()
            ->toArray();

        $items = array_map(
            fn (Endorsement $endorsement) => $this->endorsementToArray($endorsement),
            $endorsements
        );

        return response()->json([
            'items' => array_values($items),
            'itemsMax' => count($items),
        ], Response::HTTP_OK);
    }

    public function addEndorsement(IlluminateRequest $request): JsonResponse
    {
        $submission = $this->getAuthorizedSubmission();

        $publication = $submission->getCurrentPublication();

        $name = $request->input('name');
        $email = $request->input('email');

        $errors = $this->validateEndorsementData($name, $email, $publication, $this->getContextId());
        if (!empty($errors)) {
            return response()->json(['errors' => $errors], Response::HTTP_BAD_REQUEST);
        }

        $endorsement = Repo::endorsement()->newDataObject([
            'contextId' => $this->getContextId(),
            'name' => $name,
            'email' => $email,
            'publicationId' => $publication->getId(),
        ]);
        Repo::endorsement()->add($endorsement);

        $plugin = $this->getPlugin();
        if (!$submission->getData('submissionProgress')) {
            $plugin->sendEmailToEndorser($publication, $endorsement);
        }

        $plugin->writeOnActivityLog(
            $submission->getId(),
            'plugins.generic.plauditPreEndorsement.log.endorsementAdded',
            ['endorserName' => $endorsement->getName(), 'endorserEmail' => $endorsement->getEmail()]
        );

        return response()->json($this->endorsementToArray($endorsement), Response::HTTP_CREATED);
    }

    public function editEndorsement(IlluminateRequest $request): JsonResponse
    {
        $submission = $this->getAuthorizedSubmission();

        $endorsement = $this->getEndorsementForSubmission($request, $submission);
        if ($endorsement instanceof JsonResponse) {
            return $endorsement;
        }

        $publication = $submission->getCurrentPublication();
        if (!$publication || !EndorsementService::canEdit($endorsement, $publication)) {
            return response()->json(
                ['error' => __('api.403.unauthorized')],
                Response::HTTP_FORBIDDEN
            );
        }

        $name = $request->input('name');
        $email = $request->input('email');

        $errors = $this->validateEndorsementData(
            $name,
            $email,
            $publication,
            $this->getContextId(),
            $endorsement->getId()
        );
        if (!empty($errors)) {
            return response()->json(['errors' => $errors], Response::HTTP_BAD_REQUEST);
        }

        $endorserChanged = ($email != $endorsement->getEmail());
        $params = ['name' => $name, 'email' => $email];
        if ($endorserChanged) {
            $params['orcid'] = null;
        }
        Repo::endorsement()->edit($endorsement, $params);

        $updatedEndorsement = Repo::endorsement()->get($endorsement->getId(), $this->getContextId());

        if (!$submission->getData('submissionProgress')) {
            $this->getPlugin()->sendEmailToEndorser($publication, $updatedEndorsement, $endorserChanged);
        }

        return response()->json($this->endorsementToArray($updatedEndorsement), Response::HTTP_OK);
    }

    public function deleteEndorsement(IlluminateRequest $request): JsonResponse
    {
        $submission = $this->getAuthorizedSubmission();

        $endorsement = $this->getEndorsementForSubmission($request, $submission);
        if ($endorsement instanceof JsonResponse) {
            return $endorsement;
        }

        $publication = $submission->getCurrentPublication();
        if (!$publication || !EndorsementService::canDelete($endorsement, $publication, $this->currentUserHasEditorialAccess($submission))) {
            return response()->json(
                ['error' => __('api.403.unauthorized')],
                Response::HTTP_FORBIDDEN
            );
        }

        Repo::endorsement()->delete($endorsement);

        $this->getPlugin()->writeOnActivityLog(
            $submission->getId(),
            'plugins.generic.plauditPreEndorsement.log.endorsementRemoved',
            ['endorserName' => $endorsement->getName(), 'endorserEmail' => $endorsement->getEmail()]
        );

        return response()->json([
            'message' => __('plugins.generic.plauditPreEndorsement.api.endorsementDeleted'),
        ], Response::HTTP_OK);
    }

    public function sendEndorsement(IlluminateRequest $request): JsonResponse
    {
        $submission = $this->getAuthorizedSubmission();

        $endorsement = $this->getEndorsementForSubmission($request, $submission);
        if ($endorsement instanceof JsonResponse) {
            return $endorsement;
        }

        if (!EndorsementService::canSendManually($endorsement, $submission->getCurrentPublication())) {
            return response()->json(
                ['error' => __('plugins.generic.plauditPreEndorsement.api.endorsementNotReadyToSend')],
                Response::HTTP_CONFLICT
            );
        }

        $plugin = $this->getPlugin();
        (new EndorsementService($this->getContextId(), $plugin))->sendEndorsement($endorsement);

        return response()->json([
            'message' => __('plugins.generic.plauditPreEndorsement.sendEndorsementToPlauditNotification'),
        ], Response::HTTP_OK);
    }

    private function getAuthorizedSubmission(): Submission
    {
        return $this->getAuthorizedContextObject(Application::ASSOC_TYPE_SUBMISSION);
    }

    /**
     * Loads the endorsement from the route and verifies it belongs to one of
     * the submission's publications — prevents cross-submission access.
     */
    private function getEndorsementForSubmission(IlluminateRequest $request, Submission $submission): Endorsement|JsonResponse
    {
        $endorsementId = (int) $request->route('endorsementId');
        $endorsement = Repo::endorsement()->get($endorsementId, $this->getContextId());

        if (!$endorsement) {
            return response()->json(
                ['error' => __('plugins.generic.plauditPreEndorsement.api.endorsementNotFound')],
                Response::HTTP_NOT_FOUND
            );
        }

        if (!in_array($endorsement->getPublicationId(), $this->collectPublicationIds($submission), true)) {
            return response()->json(
                ['error' => __('plugins.generic.plauditPreEndorsement.api.endorsementNotFound')],
                Response::HTTP_NOT_FOUND
            );
        }

        return $endorsement;
    }

    private function currentUserHasEditorialAccess(Submission $submission): bool
    {
        $userRoles = array_map('intval', (array) $this->getAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES));
        if (!empty(array_intersect($userRoles, [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER]))) {
            return true;
        }

        $accessibleStages = (array) $this->getAuthorizedContextObject(Application::ASSOC_TYPE_ACCESSIBLE_WORKFLOW_STAGES);
        $stageRoles = array_map('intval', (array) ($accessibleStages[$submission->getData('stageId')] ?? []));
        return !empty(array_intersect($stageRoles, self::SENDING_STAGE_ROLES));
    }

    private function collectPublicationIds(Submission $submission): array
    {
        $publications = $submission->getData('publications') ?: [];
        $ids = [];
        foreach ($publications as $publication) {
            $ids[] = $publication->getId();
        }
        return $ids;
    }

    private function getContextId(): int
    {
        return (int) Application::get()->getRequest()->getContext()->getId();
    }

    private function getPlugin()
    {
        return PluginRegistry::getPlugin('generic', 'plauditpreendorsementplugin');
    }

    private function endorsementToArray(Endorsement $endorsement): array
    {
        return [
            'id' => $endorsement->getId(),
            'contextId' => $endorsement->getContextId(),
            'publicationId' => $endorsement->getPublicationId(),
            'name' => $endorsement->getName(),
            'email' => $endorsement->getEmail(),
            'status' => $endorsement->getStatus(),
            'orcid' => $endorsement->getOrcid(),
            'emailCount' => $endorsement->getEmailCount(),
        ];
    }

    private function validateEndorsementData(?string $name, ?string $email, $publication, int $contextId, ?int $excludeId = null): array
    {
        $errors = [];

        if (empty($name)) {
            $errors['name'] = [__('plugins.generic.plauditPreEndorsement.endorserNameRequired')];
        }

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = [__('plugins.generic.plauditPreEndorsement.endorsementEmailInvalid')];
            return $errors;
        }

        $existingEndorsement = Repo::endorsement()->getByEmail($email, $publication->getId(), $contextId);
        if ($existingEndorsement && $existingEndorsement->getId() !== $excludeId) {
            $errors['email'] = [__('plugins.generic.plauditPreEndorsement.endorserEmailDuplicate')];
            return $errors;
        }

        $authors = \APP\facades\Repo::author()->getCollector()
            ->filterByPublicationIds([$publication->getId()])
            ->getMany();

        foreach ($authors as $author) {
            if ($author->getData('email') === $email) {
                $errors['email'] = [__('plugins.generic.plauditPreEndorsement.endorsementFromAuthor')];
                break;
            }
        }

        return $errors;
    }
}
