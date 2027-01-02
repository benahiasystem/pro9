<?php

namespace Modules\DocumentaryProcedure\Services;

use Illuminate\Http\Request;
use Modules\DocumentaryProcedure\Models\DocumentaryFile;
use Modules\DocumentaryProcedure\Models\RelUserToDocumentaryOffices;

class DocumentaryFileAccess
{
    public static function authorize(Request $request, DocumentaryFile $file, ?int $officeId = null): void
    {
        abort_unless(self::allows($request, $file, $officeId), 404);
    }

    public static function allows(Request $request, DocumentaryFile $file, ?int $officeId = null): bool
    {
        $user = $request->user('web') ?: $request->user();
        if (!$user) return false;

        $reportBranch = $request->attributes->get('sabReportBranch');
        if ($reportBranch !== null && (int) $file->establishment_id !== (int) $reportBranch) {
            return false;
        }

        if ($user->type === 'admin') {
            return true;
        }

        $requiredOfficeIds = array_values(array_unique(array_filter([
            (int) $file->documentary_office_id,
            $officeId ? (int) $officeId : null,
        ], static fn ($id) => $id > 0)));
        if (!$requiredOfficeIds) return false;

        $allowedOffices = RelUserToDocumentaryOffices::query()
            ->where('user_id', $user->id)
            ->where('active', 1)
            ->whereIn('documentary_office_id', $requiredOfficeIds)
            ->distinct()
            ->count('documentary_office_id');

        return $allowedOffices === count($requiredOfficeIds);
    }
}
