@use('App\Support\Ui')
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <x-ui.field label="Subject" for="title" error="title" required class="sm:col-span-2">
                        <input id="title" type="text" wire:model="title" class="{{ Ui::CONTROL }}" placeholder="e.g. FY2026/27 Proposal Review, Baringo" maxlength="255">
                    </x-ui.field>
                    <x-ui.field label="Category" for="cat" error="activity_category_id" required>
                        <select id="cat" wire:model.live="activity_category_id" class="{{ $sel }}">
                            <option value="">Choose…</option>
                            @foreach ($categories as $c)<option value="{{ $c->id }}">{{ $c->optionLabel() }}</option>@endforeach
                        </select>
                    </x-ui.field>
                    @if ($needsCategoryDetail)
                        <x-ui.field label="Specify the category" for="cat-other" error="category_other" required>
                            <input id="cat-other" type="text" wire:model="category_other" class="{{ Ui::CONTROL }}" maxlength="150" placeholder="e.g. Partnership review">
                        </x-ui.field>
                    @endif
                    <x-ui.field label="Activity type" for="type" error="activity_type_id" :required="$fullAbout && $types->isNotEmpty()">
                        <select id="type" wire:model="activity_type_id" class="{{ $sel }}" @disabled($types->isEmpty())>
                            <option value="">{{ $activity_category_id ? 'Choose…' : 'Choose a category first' }}</option>
                            @foreach ($types as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach
                        </select>
                    </x-ui.field>
                    <x-ui.field label="Introduction and justification" for="justification" error="justification" :required="$fullAbout" class="sm:col-span-2" hint="The narration: background, why the activity is needed now, and any letter or Act it responds to. Section 1.0 of the memo.">
                        <x-ui.rich-text model="justification" id="justification" height="10rem" />
                    </x-ui.field>
                    <x-ui.field label="Objectives" for="purpose" error="purpose" required class="sm:col-span-2" hint="What the activity is for: its specific objectives or purpose. Section 2.0 of the memo.">
                        <x-ui.rich-text model="purpose" id="purpose" height="7rem" />
                    </x-ui.field>
                    <x-ui.field label="Expected outcomes" for="outputs" error="expected_outputs" :required="$fullAbout" class="sm:col-span-2" hint="The results, deliverables or achievements expected from the activity; compared with the back-to-office report. Its own section of the memo.">
                        <x-ui.rich-text model="expected_outputs" id="outputs" height="6rem" />
                    </x-ui.field>
                    <x-ui.field label="Key risks to be mitigated" for="risks" error="risks" :required="$fullAbout" class="sm:col-span-2" hint="Section 3.0 of the memo: what could go wrong if the activity does not take place, or during it.">
                        <x-ui.rich-text model="risks" id="risks" height="7rem" />
                    </x-ui.field>
                    <x-ui.field label="Request for approval" for="approval-request" error="approval_request" required class="sm:col-span-2" hint="The closing section of the memo, asking the CEO to approve the activity and its budget: the total, the team, the dates and the vote it is charged to.">
                        <x-ui.rich-text model="approval_request" id="approval-request" height="8rem" />
                    </x-ui.field>
                    <x-ui.field label="Notes" for="notes" error="notes" class="sm:col-span-2" hint="Venue, purpose or any other reference detail.">
                        <textarea id="notes" wire:model="notes" rows="2" class="{{ Ui::CONTROL }}"></textarea>
                    </x-ui.field>
                    @if ($autosavedAt !== '')
                    <p class="sm:col-span-2 text-[11px] text-slate-400"><i class="fa-solid fa-cloud-arrow-up mr-1"></i>Draft saved automatically at {{ $autosavedAt }}.</p>
                @endif
                </div>
