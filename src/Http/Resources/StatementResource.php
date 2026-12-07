<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use ClarionApp\PlaidIntegration\Models\PlaidStatementDownload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One statement as the Statements list serves it: an allow-list over the
 * replicated row, this node's download row and the link it belongs to. The
 * Plaid statement id, the file name and the attempt id are never part of it.
 * Every sentence is a constant.
 *
 * The resource wraps an array with the keys `row` (PlaidStatement),
 * `download` (this node's PlaidStatementDownload, or null) and `item` (the
 * link row on this node, or null for a peer that has not received it).
 */
class StatementResource extends JsonResource
{
    public const WAITING_MESSAGE = 'This statement is waiting to be downloaded.';
    public const ELSEWHERE_STORED_MESSAGE = 'This statement is kept on the node where this link was made.';
    public const ELSEWHERE_WAITING_MESSAGE = 'This statement has not been downloaded yet on the node where this link was made.';
    public const REMOVED_MESSAGE = 'This statement was not downloaded and is no longer updated because the link was removed.';
    public const TOO_LARGE_MESSAGE = 'This statement could not be stored because it is too large.';
    public const NOT_PDF_MESSAGE = 'This statement could not be stored because it is not a statement document.';
    public const RETRYING_FALLBACK_MESSAGE = 'This statement will be downloaded again later.';

    public function toArray(Request $request): array
    {
        /** @var array{row: PlaidStatement, download: ?PlaidStatementDownload, item: ?PlaidItem} $view */
        $view = $this->resource;
        $row = $view['row'];

        return [
            'id'        => $row->id,
            'period'    => $row->period_year === null || $row->period_month === null
                ? null
                : ['year' => (int) $row->period_year, 'month' => (int) $row->period_month],
            'posted_on' => $row->posted_on === null ? null : substr((string) $row->posted_on, 0, 10),
            'document'  => $this->document($row, $view['download'], $view['item']),
        ];
    }

    /** @return array{state: string, message: ?string, bytes: ?int, stored_at: ?string, openable: bool} */
    private function document(PlaidStatement $row, ?PlaidStatementDownload $download, ?PlaidItem $item): array
    {
        $state = fn (string $name, ?string $message) => [
            'state'     => $name,
            'message'   => $message,
            'bytes'     => null,
            'stored_at' => null,
            'openable'  => false,
        ];

        switch ($row->document_state) {
            case 'stored':
                if ($download !== null && $download->outcome === 'stored') {
                    return [
                        'state'     => 'stored',
                        'message'   => null,
                        'bytes'     => $row->document_bytes === null ? null : (int) $row->document_bytes,
                        'stored_at' => ItemResource::iso($row->stored_at),
                        'openable'  => true,
                    ];
                }

                return $state('elsewhere', self::ELSEWHERE_STORED_MESSAGE);
            case 'refused_too_large':
                return $state('refused', self::TOO_LARGE_MESSAGE);
            case 'refused_not_pdf':
                return $state('refused', self::NOT_PDF_MESSAGE);
        }

        // Waiting. A removed link is checked before whether this node holds its token:
        // a removal that kept the data deletes the token on the node that made the link.
        if ($item !== null && $item->disconnected_at !== null) {
            return $state('removed', self::REMOVED_MESSAGE);
        }
        if ($item === null || !ItemResource::hasSecret($item)) {
            return $state('elsewhere', self::ELSEWHERE_WAITING_MESSAGE);
        }
        if ($download !== null && $download->outcome === 'retrying') {
            return $state('retrying', $download->message ?? self::RETRYING_FALLBACK_MESSAGE);
        }

        return $state('waiting', self::WAITING_MESSAGE);
    }
}
