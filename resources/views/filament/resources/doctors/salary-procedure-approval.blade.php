                                @foreach ($row['items'] as $item)
                                    @if ($item['requires_salary_approval'] ?? false)
                                        <div class="flex items-center justify-end gap-2 text-[10px] font-normal" wire:key="discount-salary-approval-{{ $item['id'] }}">
                                            <span title="{{ __('discount-salary.potential') }}">{{ \App\Support\Currency::format($item['potential_doctor_share'], $row['currency']) }}</span>
                                            <label class="inline-flex cursor-pointer items-center gap-1 whitespace-nowrap">
                                                {{ __('discount-salary.pay') }}
                                                <x-filament::input.checkbox
                                                    :value="(string) $item['id']"
                                                    :attributes="new \Illuminate\View\ComponentAttributeBag([
                                                        'wire:model.live' => $approvalStatePath,
                                                        'aria-label' => __('discount-salary.pay').' — '.$item['name'],
                                                    ])"
                                                />
                                            </label>
                                        </div>
                                    @endif
                                @endforeach
