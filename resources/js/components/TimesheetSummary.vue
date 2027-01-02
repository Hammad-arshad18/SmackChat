<script setup>
/** The check-outs of a period added up, person by person. The figures come from `lib/timesheet.js`. */
import { formatDay, minutesLabel, wallClockLabel } from '@/time';

defineProps({
    sheet: { type: Object, required: true },
    // The Attendance page of this company, which has what was corrected later.
    attendance: { type: String, required: true },
});
</script>

<template>
    <div class="timesheet-sum">
        <div class="timesheet-sum-table">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Person</th>
                        <th v-if="sheet.oneDay" scope="col">In and out</th>
                        <th v-else scope="col" class="num">Days</th>
                        <th scope="col" class="num">Worked</th>
                        <th scope="col" class="num breaks">Breaks</th>
                        <th scope="col" class="num">Overtime</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in sheet.people" :key="row.person">
                        <th scope="row">{{ row.name }}</th>
                        <td v-if="sheet.oneDay" class="times">{{ wallClockLabel(row.start) }} to {{ wallClockLabel(row.end) }}</td>
                        <td v-else class="num">{{ row.days }}</td>
                        <td class="num strong">{{ minutesLabel(row.worked) }}</td>
                        <td class="num breaks">{{ minutesLabel(row.breaks) }}</td>
                        <td class="num" :class="{ none: !row.overtime }">{{ row.overtime ? minutesLabel(row.overtime) : 'None' }}</td>
                    </tr>
                </tbody>
                <tfoot v-if="sheet.people.length > 1">
                    <tr>
                        <th scope="row">{{ sheet.people.length }} people</th>
                        <td v-if="sheet.oneDay" />
                        <td v-else class="num">{{ sheet.total.days }}</td>
                        <td class="num">{{ minutesLabel(sheet.total.worked) }}</td>
                        <td class="num breaks">{{ minutesLabel(sheet.total.breaks) }}</td>
                        <td class="num">{{ sheet.total.overtime ? minutesLabel(sheet.total.overtime) : 'None' }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <ul v-if="sheet.remarks.length || sheet.outside">
            <li v-for="(row, index) in sheet.remarks" :key="index">{{ row.says }}{{ sheet.oneDay ? '' : `, ${formatDay(row.day)}` }}.</li>
            <li v-if="sheet.outside">{{ sheet.outside === 1 ? 'One shift was' : `${sheet.outside} shifts were` }} partly outside office hours.</li>
        </ul>
        <p class="fine">As it was posted at check-out. Only shifts that were posted are in it, and hours that were corrected later are on the <RouterLink class="text-link" :to="attendance">Attendance page</RouterLink>.</p>
    </div>
</template>
