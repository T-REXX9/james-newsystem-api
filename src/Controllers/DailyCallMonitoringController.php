<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Response;
use App\Repositories\CallReportRepository;
use App\Repositories\CustomerDatabaseRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\DailyCallMonitoringRepository;
use App\Support\IncidentReportExplanationStore;
use App\Support\Exceptions\HttpException;
use App\Support\CustomerMergeRedirectResolver;
use InvalidArgumentException;

final class DailyCallMonitoringController
{
    public function __construct(
        private readonly DailyCallMonitoringRepository $repo,
        private readonly CallReportRepository $callReportRepo,
        private readonly CustomerDatabaseRepository $customerDatabaseRepo,
        private readonly CustomerRepository $customerRepo,
        private readonly ?CustomerMergeRedirectResolver $redirects = null
    ) {
    }

    private function resolveContactId(int $mainId, string $contactId): string
    {
        $contactId = trim($contactId);
        if ($contactId === '') {
            return $contactId;
        }
        return $this->redirects?->resolve($mainId, $contactId)['session_id'] ?? $contactId;
    }

    private function validatedDoNotContactReason(array $body): string
    {
        $rawReasonOption = $body['reason_option'] ?? null;
        if (!is_string($rawReasonOption)) {
            throw new HttpException(422, 'Select a valid Do Not Call reason');
        }
        $reasonOption = trim($rawReasonOption);
        $allowed = [
            'Contact number can’t be reached',
            'Do not sell diesel parts',
            'Not interested',
            'Other reasons',
        ];
        if (!in_array($reasonOption, $allowed, true)) {
            throw new HttpException(422, 'Select a valid Do Not Call reason');
        }
        $rawReason = $body['reason'] ?? null;
        if (!is_string($rawReason)) {
            throw new HttpException(422, 'A reason is required for Do Not Call');
        }
        $reason = trim($rawReason);
        if ($reasonOption !== 'Other reasons' && $reason !== $reasonOption) {
            throw new HttpException(422, 'The selected Do Not Call reason is invalid');
        }
        if ($reason === '') {
            throw new HttpException(422, 'A reason is required for Do Not Call');
        }
        $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
        if ($reasonLength > 500) {
            throw new HttpException(422, 'Do Not Call reason must be 500 characters or fewer');
        }
        return $reason;
    }

    public function excelRows(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        $status = (string) ($query['status'] ?? 'all');
        $search = (string) ($query['search'] ?? '');

        return $this->repo->getExcelRows(
            $mainId,
            $status,
            $search,
            $this->authenticatedViewerUserId($body)
        );
    }

    public function salesPerformanceDashboard(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        $year = (int) ($query['year'] ?? date('Y'));
        if ($year < 2000 || $year > ((int) date('Y') + 1)) {
            throw new HttpException(422, 'year is invalid');
        }
        return $this->repo->getSalesPerformanceDashboard($mainId, $year);
    }

    public function salesColorBreakdown(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        // This company-wide summary is read-only, but still requires an
        // authenticated staff account and is always scoped to its token tenant.
        $this->authenticatedViewerUserId($body);
        return $this->repo->getDailyCallSalesColorBreakdown($mainId);
    }

    public function masterList(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $fromDate = trim((string) ($query['from_date'] ?? '2025-10-01'));
        $search = trim((string) ($query['search'] ?? ''));

        return $this->repo->getPurchaseMasterList(
            $mainId,
            $fromDate,
            $search,
            $this->authenticatedViewerUserId($body)
        );
    }

    public function outstandingBalances(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        return [
            'balances' => (object) $this->repo->getOutstandingBalances($mainId, $this->authenticatedViewerUserId($body)),
        ];
    }

    public function ownerSnapshot(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        return $this->repo->getOwnerSnapshot($mainId);
    }

    public function agentSnapshot(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $viewerUserId = $this->authenticatedViewerUserId($body);
        if (!$this->repo->isSalesAgentAccount($mainId, $viewerUserId)) {
            throw new HttpException(403, 'Only sales agents can access the Daily Call agent snapshot.');
        }

        return $this->repo->getAgentSnapshot($mainId, $viewerUserId);
    }

    public function companyDoNotContactCustomers(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        $viewerUserId = $this->authenticatedViewerUserId($body);
        return $this->repo->getCompanyDoNotContactCustomersForAgent($mainId, $viewerUserId);
    }

    public function callBookmark(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, []);
        $userId = $this->authenticatedViewerUserId($body);

        return ['contact_id' => $this->repo->getDailyCallBookmark($mainId, $userId)];
    }

    public function setCallBookmark(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $userId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($userId <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and authenticated agent are required');
        }
        if ((int) ($claims['main_userid'] ?? 0) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        $contactId = trim((string) ($body['contact_id'] ?? ''));
        if ($contactId !== '') {
            $contactId = $this->resolveContactId($mainId, $contactId);
            $this->repo->assertCustomerViewAccess($mainId, $contactId, $userId);
        } else {
            $contactId = null;
        }

        return ['contact_id' => $this->repo->setDailyCallBookmark($mainId, $userId, $contactId)];
    }

    public function setDoNotContactFlag(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        if ((string) ($claims['user_type'] ?? '') !== '1') {
            throw new HttpException(403, 'Only a Master User can update the Do Not Call flag');
        }
        $userId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($userId <= 0 || $mainId <= 0 || (int) ($claims['main_userid'] ?? 0) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $contactId = trim((string) ($body['contact_id'] ?? ''));
        if ($contactId === '') throw new HttpException(422, 'contact_id is required');
        $marked = filter_var($body['marked'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $reason = $marked ? $this->validatedDoNotContactReason($body) : '';
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $userId);
        return ['marked' => $this->repo->setDoNotContactFlag($mainId, $contactId, $userId, $marked, $reason)];
    }

    public function setDoNotContactFlagsBulk(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        if ((string) ($claims['user_type'] ?? '') !== '1') {
            throw new HttpException(403, 'Only a Master User can update Do Not Call flags');
        }
        $userId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($userId <= 0 || $mainId <= 0 || (int) ($claims['main_userid'] ?? 0) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        $rawContactIds = $body['contact_ids'] ?? null;
        if (!is_array($rawContactIds) || $rawContactIds === []) {
            throw new HttpException(422, 'contact_ids must contain at least one customer');
        }
        if (count($rawContactIds) > 5000) {
            throw new HttpException(422, 'A maximum of 5,000 customers can be marked at once');
        }
        $contactIds = [];
        foreach ($rawContactIds as $rawContactId) {
            if (!is_string($rawContactId) && !is_int($rawContactId)) {
                throw new HttpException(422, 'Each contact_id must be a string or integer');
            }
            $contactId = trim((string) $rawContactId);
            if ($contactId === '' || strlen($contactId) > 64) {
                throw new HttpException(422, 'Each contact_id must be between 1 and 64 characters');
            }
            $contactIds[] = $this->resolveContactId($mainId, $contactId);
        }
        $contactIds = array_values(array_unique($contactIds));
        if (!is_string($body['reason'] ?? null)) {
            throw new HttpException(422, 'A shared reason is required to mark customers Do Not Call');
        }
        $reason = $this->validatedDoNotContactReason($body);

        foreach ($contactIds as $contactId) {
            $this->repo->assertCustomerViewAccess($mainId, $contactId, $userId);
        }
        $markedCount = $this->repo->setDoNotContactFlagsBulk($mainId, $contactIds, $userId, $reason);
        return ['marked_count' => $markedCount];
    }

    public function customerPurchaseHistory(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $this->authenticatedViewerUserId($body));

        return $this->repo->getCustomerPurchaseHistory($mainId, $contactId);
    }

    public function customerProfile(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $this->authenticatedViewerUserId($body));

        $record = $this->customerDatabaseRepo->getCustomer($mainId, $contactId);
        if ($record === null) {
            throw new HttpException(404, 'Customer not found');
        }
        return $record;
    }

    public function customerMetrics(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $this->authenticatedViewerUserId($body));

        return $this->customerRepo->getCustomerLedger($contactId, 'detailed', 'all', null, null, $mainId);
    }

    public function customerSalesReports(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $this->authenticatedViewerUserId($body));

        return $this->repo->getCustomerSalesReports($mainId, $contactId);
    }

    public function customerIncidentReports(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $this->authenticatedViewerUserId($body));

        return $this->repo->getCustomerIncidentReports($mainId, $contactId);
    }

    public function createIncidentReport(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $authenticatedUserId = (int) ($claims['sub'] ?? 0);
        if ($authenticatedUserId <= 0) {
            throw new HttpException(401, 'Invalid authenticated account');
        }

        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        $required = ['id', 'contact_id', 'report_date', 'report_time', 'incident_date', 'incident_time', 'issue_type', 'description', 'reported_by', 'done_by'];
        foreach ($required as $field) {
            if (trim((string) ($body[$field] ?? '')) === '') {
                throw new HttpException(422, "{$field} is required");
            }
        }
        $body['contact_id'] = $this->resolveContactId($mainId, trim((string) $body['contact_id']));

        $issueType = trim((string) $body['issue_type']);
        if (!in_array($issueType, ['product_quality', 'service_quality', 'delivery', 'lbc_rto', 'other'], true)) {
            throw new HttpException(422, 'issue_type is invalid');
        }
        // Case 189: every incident report is filed against an order ref # of the customer.
        $order = is_array($body['order'] ?? null) ? $body['order'] : [];
        if (trim((string) ($order['type'] ?? '')) === '' || trim((string) ($order['refno'] ?? '')) === '') {
            throw new HttpException(422, 'Select the order ref # (DR / Invoice) for this incident report.');
        }
        $items = is_array($body['items'] ?? null) ? array_values($body['items']) : [];
        if (in_array($issueType, ['product_quality', 'delivery'], true) && $items === []) {
            throw new HttpException(422, 'Select at least one affected part from the order.');
        }
        try {
            $subject = IncidentReportExplanationStore::normalizeSubject($body['subject'] ?? '');
        } catch (InvalidArgumentException $error) {
            throw new HttpException(422, $error->getMessage());
        }

        try {
            return $this->repo->createIncidentReport($mainId, $authenticatedUserId, [
                'id' => trim((string) $body['id']),
                'contact_id' => trim((string) $body['contact_id']),
                'report_date' => $body['report_date'],
                'report_time' => $body['report_time'],
                'incident_date' => $body['incident_date'],
                'incident_time' => $body['incident_time'],
                'issue_type' => $issueType,
                'subject' => $subject,
                'description' => trim((string) $body['description']),
                'reported_by' => trim((string) $body['reported_by']),
                'done_by' => trim((string) $body['done_by']),
                'attachments' => $body['attachments'] ?? [],
                'related_transactions' => [],
                'order' => $order,
                'items' => $items,
                'notes' => isset($body['notes']) ? trim((string) $body['notes']) : null,
            ]);
        } catch (InvalidArgumentException $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    /** Case 189: the customer's DRs / Invoices an incident report can be filed against. */
    public function incidentReportOrders(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $contactId] = $this->incidentCustomerScope($params, $query, $body);

        return [
            'orders' => $this->repo->incidentReportOrders($mainId, $contactId, trim((string) ($query['search'] ?? ''))),
        ];
    }

    /** Case 189: item lines of one of the customer's orders. */
    public function incidentReportOrderLines(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $contactId] = $this->incidentCustomerScope($params, $query, $body);
        $orderType = strtolower(trim((string) ($params['orderType'] ?? '')));
        $orderRefno = trim((string) ($params['orderRefno'] ?? ''));
        if (!in_array($orderType, ['invoice', 'order_slip'], true) || $orderRefno === '') {
            throw new HttpException(422, 'orderType must be invoice or order_slip and orderRefno is required');
        }

        try {
            return $this->repo->incidentReportOrderLines($mainId, $contactId, $orderType, $orderRefno);
        } catch (\RuntimeException $error) {
            throw new HttpException(404, $error->getMessage());
        }
    }

    /** Case 189: set the order ref # and parts of a pending incident report. */
    public function setIncidentReportOrder(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $userId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($userId <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and an authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $reportId = trim((string) ($params['reportId'] ?? ''));
        $order = is_array($body['order'] ?? null) ? $body['order'] : [];
        $orderType = strtolower(trim((string) ($order['type'] ?? '')));
        $orderRefno = trim((string) ($order['refno'] ?? ''));
        if ($reportId === '' || $orderType === '' || $orderRefno === '') {
            throw new HttpException(422, 'Select the order ref # (DR / Invoice) for this incident report.');
        }
        $items = is_array($body['items'] ?? null) ? array_values($body['items']) : [];

        try {
            return $this->repo->setIncidentReportOrder($mainId, $userId, $reportId, $orderType, $orderRefno, $items);
        } catch (InvalidArgumentException $error) {
            throw new HttpException(422, $error->getMessage());
        } catch (\RuntimeException $error) {
            throw new HttpException(409, $error->getMessage());
        }
    }

    /**
     * @return array{0:int, 1:string}
     */
    private function incidentCustomerScope(array $params, array $query, array $body): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $this->authenticatedViewerUserId($body));

        return [$mainId, $contactId];
    }

    /**
     * Correct an incident report's message (description / notes). Allowed only
     * on the day the report was filed and while it is still pending.
     */
    public function updateIncidentReportMessage(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $mainId = (int) ($body['main_id'] ?? 0);
        if ((int) ($claims['sub'] ?? 0) <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and an authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $reportId = trim((string) ($params['reportId'] ?? ''));
        if ($reportId === '') {
            throw new HttpException(422, 'reportId is required');
        }
        $description = trim((string) ($body['description'] ?? ''));
        if ($description === '') {
            throw new HttpException(422, 'description is required');
        }
        $notes = isset($body['notes']) ? trim((string) $body['notes']) : null;

        // Owner rule: staff can correct it within 24 hours; the Master User any time.
        $isMaster = (string) ($claims['user_type'] ?? '') === '1';
        try {
            return $this->repo->updateIncidentReportMessage($mainId, $reportId, $description, $notes, $isMaster);
        } catch (\RuntimeException $error) {
            throw new HttpException(409, $error->getMessage());
        }
    }

    /** Case 189: add another "explain the incident" entry, with optional new evidence. */
    public function addIncidentReportExplanation(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId, $reportId] = $this->incidentWriteScope($params, $body);
        $explanation = trim((string) ($body['explanation'] ?? ''));
        if ($explanation === '') {
            throw new HttpException(422, 'Explain the incident before saving.');
        }
        if (strlen($explanation) > 10000) {
            throw new HttpException(422, 'The explanation cannot exceed 10000 characters.');
        }

        try {
            $attachments = IncidentReportExplanationStore::normalizeAttachments($body['attachments'] ?? []);
            return $this->repo->addIncidentReportExplanation($mainId, $userId, $reportId, $explanation, $attachments);
        } catch (InvalidArgumentException $error) {
            throw new HttpException(422, $error->getMessage());
        } catch (\RuntimeException $error) {
            throw new HttpException(404, $error->getMessage());
        }
    }

    /** Case 189: change an added explanation (staff: own entry within 24 hours; Master User: any). */
    public function updateIncidentReportExplanation(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId, $reportId] = $this->incidentWriteScope($params, $body);
        $explanationId = (int) ($params['explanationId'] ?? 0);
        if ($explanationId <= 0) {
            throw new HttpException(422, 'explanationId is required');
        }
        $explanation = trim((string) ($body['explanation'] ?? ''));
        if ($explanation === '') {
            throw new HttpException(422, 'Explain the incident before saving.');
        }
        if (strlen($explanation) > 10000) {
            throw new HttpException(422, 'The explanation cannot exceed 10000 characters.');
        }
        $claims = (array) ($body['__auth_claims'] ?? []);
        $isMaster = (string) ($claims['user_type'] ?? '') === '1';

        try {
            return $this->repo->updateIncidentReportExplanation($mainId, $userId, $isMaster, $reportId, $explanationId, $explanation);
        } catch (InvalidArgumentException $error) {
            throw new HttpException(422, $error->getMessage());
        } catch (\RuntimeException $error) {
            throw new HttpException($error->getCode() === 403 ? 403 : 404, $error->getMessage());
        }
    }

    /** Case 189: set the subject (factory defect, not the same as sample, wrong item, others). */
    public function setIncidentReportSubject(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, , $reportId] = $this->incidentWriteScope($params, $body);
        try {
            $subject = IncidentReportExplanationStore::normalizeSubject($body['subject'] ?? '');
            return $this->repo->setIncidentReportSubject($mainId, $reportId, $subject);
        } catch (InvalidArgumentException $error) {
            throw new HttpException(422, $error->getMessage());
        } catch (\RuntimeException $error) {
            throw new HttpException(409, $error->getMessage());
        }
    }

    /** @return array{0:int, 1:int, 2:string} */
    private function incidentWriteScope(array $params, array $body): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $userId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($userId <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and an authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $reportId = trim((string) ($params['reportId'] ?? ''));
        if ($reportId === '') {
            throw new HttpException(422, 'reportId is required');
        }

        return [$mainId, $userId, $reportId];
    }

    public function reviewIncidentReport(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $authenticatedUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($authenticatedUserId <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and an authenticated reviewer are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        // Sales return approval is Master User only; a staff "approve"
        // permission on Sales Return is not enough.
        if ((string) ($claims['user_type'] ?? '') !== '1') {
            throw new HttpException(403, 'Only the Master User can approve or reject a sales return');
        }
        $reportId = trim((string) ($params['reportId'] ?? ''));
        $decision = strtolower(trim((string) ($body['decision'] ?? '')));
        $disposition = isset($body['disposition']) ? strtolower(trim((string) $body['disposition'])) : null;
        $reviewerName = trim((string) ($body['reviewer_name'] ?? 'Master User')) ?: 'Master User';
        $note = trim((string) ($body['note'] ?? ''));
        if ($reportId === '') {
            throw new HttpException(422, 'reportId is required');
        }
        if (strlen($note) > 2000) {
            throw new HttpException(422, 'Decision note cannot exceed 2000 characters');
        }
        // Case 189: the reason is printed on the incident report for the customer.
        if ($note === '') {
            throw new HttpException(422, $decision === 'approved'
                ? 'Enter the reason for approving this sales return.'
                : 'Enter the reason for disapproving this sales return.');
        }

        try {
            return $this->repo->reviewIncidentReport(
                $mainId,
                $authenticatedUserId,
                $reviewerName,
                $reportId,
                $decision,
                $disposition,
                $note
            );
        } catch (InvalidArgumentException $error) {
            throw new HttpException(422, $error->getMessage());
        } catch (\RuntimeException $error) {
            throw new HttpException(409, $error->getMessage());
        }
    }

    /**
     * Get call logs for a contact
     * Replaces Supabase call_logs queries
     */
    public function callLogs(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $this->authenticatedViewerUserId($body));

        $fromDate = isset($query['from_date']) ? trim((string) $query['from_date']) : null;
        $toDate = isset($query['to_date']) ? trim((string) $query['to_date']) : null;

        return $this->repo->getCallLogs($mainId, $contactId, $fromDate, $toDate);
    }

    public function customerLogs(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $this->authenticatedViewerUserId($body));

        return $this->repo->getCustomerLogs($mainId, $contactId);
    }

    /**
     * Get return records (LBC RTO) for a contact
     * Replaces Supabase lbc_rto_records and sales_returns queries
     */
    public function returnRecords(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->authenticatedMainId($body, $query);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $this->authenticatedViewerUserId($body));

        return $this->repo->getReturnRecords($mainId, $contactId);
    }

    public function createCallLog(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $authenticatedUserId = (int) ($claims['sub'] ?? 0);
        if ($authenticatedUserId <= 0) {
            throw new HttpException(401, 'Invalid authenticated account');
        }
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        $contactId = trim((string) ($body['contact_id'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contact_id is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);

        $notes = trim((string) ($body['notes'] ?? ''));
        if ($notes === '') {
            throw new HttpException(422, 'notes is required');
        }

        $result = $this->repo->createCallLog($mainId, [
            'contact_id' => $contactId,
            'user_id' => $authenticatedUserId,
            'agent_name' => $body['agent_name'] ?? null,
            'channel' => $body['channel'] ?? 'call',
            'outcome' => $body['outcome'] ?? 'logged',
            'notes' => $notes,
            'occurred_at' => $body['occurred_at'] ?? null,
            'duration_seconds' => (int) ($body['duration_seconds'] ?? 0),
        ]);

        if (str_starts_with($notes, '[Sales Agent Report]')) {
            $reportBody = trim(substr($notes, strlen('[Sales Agent Report]')));
            $agentName = trim((string) ($body['agent_name'] ?? $result['agent_name'] ?? 'Sales Agent')) ?: 'Sales Agent';
            try {
                $thread = $this->callReportRepo->createThreadFromCallLog(
                    $mainId,
                    array_merge($result, [
                        'duration_seconds' => max(
                            (int) ($result['duration_seconds'] ?? 0),
                            (int) ($body['duration_seconds'] ?? 0)
                        ),
                        'occurred_at' => $body['occurred_at'] ?? ($result['occurred_at'] ?? null),
                    ]),
                    $authenticatedUserId,
                    $agentName,
                    $reportBody,
                    (string) ($body['outcome'] ?? $result['outcome'] ?? 'note'),
                    notifyMaster: true,
                    concern: trim((string) ($body['concern'] ?? '')) ?: null,
                    action: trim((string) ($body['action'] ?? '')) ?: null,
                );
                $result['report_thread_id'] = $thread['id'] ?? null;
            } catch (\Throwable $threadError) {
                error_log('Call report thread creation failed: ' . $threadError->getMessage());
            }
        }

        return $result;
    }

    public function claimCall(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $userId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        $contactId = trim((string) ($body['contact_id'] ?? ''));
        if ($userId <= 0 || $mainId <= 0 || $contactId === '') {
            throw new HttpException(422, 'main_id, contact_id, and authenticated agent are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        return $this->repo->claimCustomerCall($mainId, $contactId, $userId);
    }

    public function releaseCallClaim(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $userId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($userId <= 0 || $mainId <= 0 || $contactId === '') {
            throw new HttpException(422, 'main_id, contactId, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        return ['released' => $this->repo->releaseCustomerCall($mainId, $contactId, $userId)];
    }

    public function createCustomerLog(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $contactId = trim((string) ($body['contact_id'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contact_id is required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);

        $entryType = trim((string) ($body['entry_type'] ?? 'Note'));
        if ($entryType !== 'Note' && $entryType !== 'Status') {
            throw new HttpException(422, 'entry_type must be Note or Status');
        }

        $status = trim((string) ($body['status'] ?? ''));
        if ($status === '') {
            throw new HttpException(422, 'status is required');
        }

        $note = trim((string) ($body['note'] ?? ''));
        $promiseToPay = trim((string) ($body['promise_to_pay'] ?? ''));
        $comments = trim((string) ($body['comments'] ?? ''));

        if ($entryType === 'Note' && $note === '' && $promiseToPay === '' && $comments === '') {
            throw new HttpException(422, 'note, promise_to_pay, or comments is required');
        }

        try {
            return $this->repo->createCustomerLog($mainId, [
                'contact_id' => $contactId,
                'user_id' => $body['user_id'] ?? null,
                'entry_type' => $entryType,
                'topic' => $body['topic'] ?? null,
                'status' => $status,
                'note' => $note,
                'promise_to_pay' => $promiseToPay,
                'comments' => $comments,
                'attachment' => $body['attachment'] ?? null,
                'occurred_at' => $body['occurred_at'] ?? null,
            ]);
        } catch (InvalidArgumentException $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    public function callReportThreads(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($query['main_id'] ?? 0);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($viewerUserId <= 0 || $mainId <= 0 || $contactId === '') {
            throw new HttpException(422, 'main_id, contactId, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);

        try {
            $this->callReportRepo->backfillThreadsFromCallLogs($mainId, $contactId, $viewerUserId);
            return $this->callReportRepo->getThreadsByContact($mainId, $contactId, $viewerUserId);
        } catch (\Throwable $error) {
            error_log('Call report threads unavailable: ' . $error->getMessage());
            return [];
        }
    }

    public function createCallReportReply(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $senderUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        $threadId = (int) ($params['threadId'] ?? 0);
        if ($senderUserId <= 0 || $mainId <= 0 || $threadId <= 0) {
            throw new HttpException(422, 'main_id, threadId, and authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        $thread = $this->callReportRepo->getThreadById($mainId, $threadId, $senderUserId);
        if ($thread === null) {
            throw new HttpException(404, 'Report thread was not found.');
        }
        $threadContactId = trim((string) ($thread['contact_id'] ?? ''));
        if ($threadContactId !== '') {
            $this->repo->assertCustomerCanBeContacted($mainId, $this->resolveContactId($mainId, $threadContactId));
        }

        $senderName = $this->callReportRepo->resolveAccountDisplayName($senderUserId) ?: 'Master User';
        $messageBody = trim((string) ($body['body'] ?? ''));
        $attachmentUrl = trim((string) ($body['attachment_url'] ?? ''));
        $attachmentMime = trim((string) ($body['attachment_mime'] ?? ''));
        $userType = (string) ($claims['user_type'] ?? '');
        $senderRole = $userType === '1' ? 'master' : 'agent';

        return $this->callReportRepo->addReply(
            $mainId,
            $threadId,
            $senderUserId,
            $senderName,
            $senderRole,
            $messageBody,
            $attachmentUrl !== '' ? $attachmentUrl : null,
            $attachmentMime !== '' ? $attachmentMime : null
        );
    }

    public function salesReportConversation(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($query['main_id'] ?? 0);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($viewerUserId <= 0 || $mainId <= 0 || $contactId === '') {
            throw new HttpException(422, 'main_id, contactId, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);

        return $this->callReportRepo->getUnifiedConversation($mainId, $contactId, $viewerUserId);
    }

    public function createSalesReportMessage(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $senderUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($senderUserId <= 0 || $mainId <= 0 || $contactId === '') {
            throw new HttpException(422, 'main_id, contactId, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $senderUserId);
        $messageBody = trim((string) ($body['body'] ?? ''));
        $isPriorityListOverrideEntry = str_starts_with($messageBody, 'Priority List Override:');
        if ($isPriorityListOverrideEntry) {
            if ((string) ($claims['user_type'] ?? '') !== '1') {
                throw new HttpException(403, 'Only the Master User can change a Priority List override.');
            }
            $isEnabledEntry = preg_match('/^Priority List Override: Enabled\nReason: .{1,500}$/sD', $messageBody) === 1;
            $isRemovedEntry = $messageBody === 'Priority List Override: Removed';
            if (!$isEnabledEntry && !$isRemovedEntry) {
                throw new HttpException(422, 'A valid Priority List override action and reason are required.');
            }
        }
        $isDoNotContactStatusNote = ($body['status_note'] ?? false) === true;
        if ($isDoNotContactStatusNote) {
            if ((string) ($claims['user_type'] ?? '') !== '1') {
                throw new HttpException(403, 'Only the Master User can record a Do Not Contact status note.');
            }
            if (!preg_match('/^Do Not Contact\\nReason: .{1,500}$/s', trim((string) ($body['body'] ?? '')))) {
                throw new HttpException(422, 'A valid Do Not Contact reason is required.');
            }
            $this->repo->assertCustomerIsDoNotContact($mainId, $contactId);
        } elseif (!$isPriorityListOverrideEntry) {
            $this->repo->assertCustomerCanBeContacted($mainId, $contactId);
        }

        $senderName = $this->callReportRepo->resolveAccountDisplayName($senderUserId) ?: 'Staff';
        $attachmentUrl = trim((string) ($body['attachment_url'] ?? ''));
        $attachmentMime = trim((string) ($body['attachment_mime'] ?? ''));
        $userType = (string) ($claims['user_type'] ?? '');
        $senderRole = $userType === '1' ? 'master' : 'agent';

        return $this->callReportRepo->addContactMessage(
            $mainId,
            $contactId,
            $senderUserId,
            $senderName,
            $senderRole,
            $messageBody,
            $attachmentUrl !== '' ? $attachmentUrl : null,
            $attachmentMime !== '' ? $attachmentMime : null
        );
    }

    public function markSalesReportConversationRead(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? $query['main_id'] ?? 0);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($viewerUserId <= 0 || $mainId <= 0 || $contactId === '') {
            throw new HttpException(422, 'main_id, contactId, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);

        return ['read' => $this->callReportRepo->markContactConversationRead($mainId, $contactId, $viewerUserId)];
    }

    public function deleteSalesReportMessage(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        $messageId = trim((string) ($params['messageId'] ?? ''));
        $reason = trim((string) ($body['reason'] ?? ''));
        if ($viewerUserId <= 0 || $mainId <= 0 || $contactId === '' || $messageId === '') {
            throw new HttpException(422, 'main_id, contactId, messageId, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        if ((string) ($claims['user_type'] ?? '') !== '1') {
            throw new HttpException(403, 'Only the Master User can delete Call Report messages.');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);
        return $this->callReportRepo->deleteConversationMessage($mainId, $contactId, $messageId, $viewerUserId, $reason);
    }

    public function updateSalesReportMessage(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        $messageId = trim((string) ($params['messageId'] ?? ''));
        if ($viewerUserId <= 0 || $mainId <= 0 || $contactId === '' || $messageId === '') {
            throw new HttpException(422, 'main_id, contactId, messageId, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        if (!$this->repo->isSalesAgentAccount($mainId, $viewerUserId)) {
            throw new HttpException(403, 'Only sales agents can edit their own Call Report messages.');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);
        return $this->callReportRepo->updateAgentConversationMessage(
            $mainId,
            $contactId,
            $messageId,
            $viewerUserId,
            (string) ($body['body'] ?? '')
        );
    }

    public function salesReportMessageEditHistory(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($query['main_id'] ?? $body['main_id'] ?? 0);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        $messageId = trim((string) ($params['messageId'] ?? ''));
        if ($viewerUserId <= 0 || $mainId <= 0 || $contactId === '' || $messageId === '') {
            throw new HttpException(422, 'main_id, contactId, messageId, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);
        return ['history' => $this->callReportRepo->getConversationMessageEditHistory($mainId, $contactId, $messageId, $viewerUserId)];
    }

    public function uploadSalesReportAttachment(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        $contactId = trim((string) ($body['contact_id'] ?? ''));
        $imageData = (string) ($body['image_data'] ?? '');
        if ($viewerUserId <= 0 || $mainId <= 0 || $contactId === '' || trim($imageData) === '') {
            throw new HttpException(422, 'main_id, contact_id, image_data, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);

        return $this->callReportRepo->storeConversationImage($imageData, $contactId);
    }


    public function downloadSalesReportAttachment(array $params = [], array $query = [], array $body = []): ?array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($query['main_id'] ?? $body['main_id'] ?? 0);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        $filename = trim((string) ($params['filename'] ?? ''));
        if ($viewerUserId <= 0 || $mainId <= 0 || $contactId === '' || $filename === '') {
            throw new HttpException(422, 'main_id, contactId, filename, and authenticated account are required');
        }
        $contactId = $this->resolveContactId($mainId, $contactId);
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);

        $file = $this->callReportRepo->resolveAttachmentForDownload($contactId, $filename);
        $bytes = filesize($file['path']);
        if ($bytes === false) {
            throw new HttpException(500, 'Unable to read attachment.');
        }
        $handle = fopen($file['path'], 'rb');
        if ($handle === false) {
            throw new HttpException(500, 'Unable to open attachment.');
        }

        http_response_code(200);
        header('Content-Type: ' . $file['mime']);
        header('Content-Length: ' . (string) $bytes);
        header('Content-Disposition: inline; filename="' . $file['filename'] . '"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        Response::flush();
        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 1024 * 64);
                if ($chunk === false || $chunk === '') break;
                echo $chunk;
                Response::flush();
            }
        } finally {
            fclose($handle);
        }
        return null;
    }

    public function salesReportUnreadCounts(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($query['main_id'] ?? $body['main_id'] ?? 0);
        if ($viewerUserId <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        $rawIds = $query['contact_ids'] ?? $body['contact_ids'] ?? [];
        if (is_string($rawIds)) {
            $rawIds = array_filter(array_map('trim', explode(',', $rawIds)));
        }
        if (!is_array($rawIds)) {
            $rawIds = [];
        }
        $contactIds = [];
        foreach ($rawIds as $rawId) {
            $contactId = trim((string) $rawId);
            if ($contactId === '') continue;
            $contactId = $this->resolveContactId($mainId, $contactId);
            try {
                $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);
                $contactIds[] = $contactId;
            } catch (HttpException) {
            }
        }
        return [
            'counts' => $this->callReportRepo->getUnreadCountsForContacts($mainId, $contactIds, $viewerUserId),
            'reported_contact_ids' => $this->callReportRepo->getReportedContactIds($mainId, $contactIds),
        ];
    }

    /**
     * Every unread Call Report count for the signed-in viewer, limited to the
     * customers they may see. Used by the Daily Call master list badge.
     */
    public function salesReportUnreadSummary(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($query['main_id'] ?? $body['main_id'] ?? 0);
        if ($viewerUserId <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        $counts = $this->callReportRepo->getAllUnreadCountsForViewer($mainId, $viewerUserId);
        $viewable = array_flip($this->repo->filterViewableContactIds($mainId, array_keys($counts), $viewerUserId));
        $result = [];
        foreach ($counts as $contactId => $count) {
            if (isset($viewable[(string) $contactId])) {
                $result[(string) $contactId] = $count;
            }
        }

        return [
            'counts' => $result,
            'total_contacts' => count($result),
        ];
    }

    /**
     * "Mark all read": clear every unread Call Report the viewer can see.
     */
    public function markAllSalesReportConversationsRead(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? $query['main_id'] ?? 0);
        if ($viewerUserId <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        $unread = array_map('strval', array_keys($this->callReportRepo->getAllUnreadCountsForViewer($mainId, $viewerUserId)));
        $viewable = $this->repo->filterViewableContactIds($mainId, $unread, $viewerUserId);

        return ['marked' => $this->callReportRepo->markContactsConversationRead($mainId, $viewable, $viewerUserId)];
    }

    public function dailySubmittedSalesReports(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($query['main_id'] ?? $body['main_id'] ?? 0);
        $date = trim((string) ($query['date'] ?? ''));
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($viewerUserId <= 0 || $mainId <= 0 || !$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
            throw new HttpException(422, 'main_id, date, and authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        $rawIds = $query['contact_ids'] ?? [];
        if (is_string($rawIds)) {
            $rawIds = array_filter(array_map('trim', explode(',', $rawIds)));
        }
        if (!is_array($rawIds)) {
            $rawIds = [];
        }
        $contactIds = [];
        foreach (array_slice($rawIds, 0, 500) as $rawId) {
            $contactId = trim((string) $rawId);
            if ($contactId === '') continue;
            $contactId = $this->resolveContactId($mainId, $contactId);
            try {
                $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);
                $contactIds[] = $contactId;
            } catch (HttpException) {
            }
        }

        return ['contact_ids' => $this->callReportRepo->getSubmittedReportContactIds($mainId, $viewerUserId, $contactIds, $date)];
    }

    public function markCallReportThreadRead(array $params = [], array $query = [], array $body = []): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        $threadId = (int) ($params['threadId'] ?? 0);
        if ($viewerUserId <= 0 || $mainId <= 0 || $threadId <= 0) {
            throw new HttpException(422, 'main_id, threadId, and authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }

        return ['read' => $this->callReportRepo->markThreadRead($mainId, $threadId, $viewerUserId)];
    }

    private function authenticatedViewerUserId(array $body): int
    {
        $userId = (int) (($body['__auth_claims']['sub'] ?? 0));
        if ($userId <= 0) {
            throw new HttpException(401, 'Authenticated account is required');
        }
        return $userId;
    }

    private function authenticatedMainId(array $body, array $query): int
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $mainId = (int) ($claims['main_userid'] ?? $query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        return $mainId;
    }
}
