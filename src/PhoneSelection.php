<?php
declare(strict_types=1);
namespace Kienzlefon;

use React\Promise\PromiseInterface;

/** The authenticated proxy supplies a pseudonymous user. Only the middleware creates Fon sessions. */
final class PhoneSelection
{
    private ?RoutingJournal $journal = null;
    private array $desks = [];

    public function __construct(private UnifiedControl $link, private array $control) {}

    private function journal(): RoutingJournal
    {
        return $this->journal ??= new RoutingJournal($this->control['request_database']);
    }

    public function resetDesks(): void { $this->desks = []; }

    public function owner(string $user, string $pbx): string
    {
        if (!CallContract::digest($user) || $pbx !== $this->control['pbx_id']) throw new ControlError('phone_forbidden');
        return hash('sha256',$pbx.'|'.$this->control['installation_id'].'|'.$user);
    }

    public static function unavailable(): array
    {
        return ['call_control_version'=>2, 'phone_selection'=>'directory', 'permissions'=>[],
            'directory_available'=>false, 'extension'=>null, 'phone_bound'=>false, 'desk_available'=>false,
            'reason_code'=>'directory_unavailable','gdt_mode'=>'selected_extension',
            'gdt_available'=>false,'gdt_reason_code'=>'gdt_unassigned'];
    }

    public function capabilities(?string $extension = null): array
    {
        $available = $this->link->available();
        $rights = $this->link->phoneRights();
        $gdt = $extension !== null && $available && in_array('read',$rights,true);
        return ['call_control_version'=>2, 'phone_selection'=>'directory', 'permissions'=>$rights,
            'directory_available'=>$available, 'extension'=>$extension, 'phone_bound'=>$extension !== null,
            'desk_available'=>$extension !== null && $available,
            'gdt_mode'=>'selected_extension','gdt_available'=>$gdt,'gdt_reason_code'=>$gdt ? null : 'gdt_unassigned',
            'reason_code'=>!$available ? 'directory_unavailable' : (!$rights ? 'phone_forbidden'
                : ($extension === null ? 'phone_unselected' : null))];
    }

    /** Persist only after the actual state reports exactly the requested own phone. */
    public function choose(string $owner, string $extension): PromiseInterface
    {
        $instance = $this->link->instance($extension);
        $previous = $this->journal()->selection($owner)['selection'] ?? null;
        $session = CallContract::session();
        return $this->link->phone($extension,$session)->snapshot()->then(
            function ($state) use ($owner,$extension,$instance,$previous,$session) {
                CallContract::check($state['available'] && $this->link->instance($extension) === $instance);
                $selection = bin2hex(random_bytes(32));
                $this->journal()->selectPhone($owner,$previous,hash('sha256',$selection),$session,$extension,$instance);
                unset($this->desks[$owner]);
                return $this->capabilities($extension) + ['selection'=>$selection];
            });
    }

    private function selected(string $owner, string $selection, string $extension): array
    {
        $row = $this->journal()->selection($owner);
        if (!$row || $row['extension'] !== $extension || !CallContract::digest($selection)
            || !hash_equals($row['selection'],hash('sha256',$selection))) throw new ControlError('selection_changed');
        return $row;
    }

    public function release(string $owner, string $selection, string $extension): array
    {
        $row = $this->selected($owner,$selection,$extension);
        $this->journal()->forgetPhone($owner,$row['selection']);
        unset($this->desks[$owner]);
        return $this->capabilities();
    }

    public function desk(string $owner, string $selection, string $extension): CallDesk
    {
        $row = $this->selected($owner,$selection,$extension);
        try {
            if ($this->link->instance($extension) !== $row['instance']) throw new ControlError('phone_removed');
        } catch (ControlError $error) {
            if ($error->reason !== 'state_unavailable') $this->release($owner,$selection,$extension);
            throw $error;
        }
        if (($this->desks[$owner]['key'] ?? null) !== $row['selection']) {
            $current = fn()=> ($this->journal()->selection($owner)['selection'] ?? null) === $row['selection'];
            $this->desks[$owner] = ['key'=>$row['selection'],'desk'=>$this->link->phone($extension,$row['session'],$current)];
        }
        return $this->desks[$owner]['desk'];
    }
}
