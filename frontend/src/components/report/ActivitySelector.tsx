import { useMemo } from 'react';
import type { Activity } from '../../api/types';
import { SearchSelect } from '../ui/SearchSelect';

interface ActivitySelectorProps {
  activities: Activity[];
  value: string | null;
  snapshot: string;
  invalid: boolean;
  onSelect: (activity: Activity) => void;
}

export function ActivitySelector({ activities, value, snapshot, invalid, onSelect }: ActivitySelectorProps) {
  const options = useMemo(() => {
    const listed = activities.filter((activity) => activity.is_active || activity.id === value).map((activity) => ({ value: activity.id, label: activity.description }));
    return value && !listed.some((option) => option.value === value) ? [...listed, { value, label: snapshot }] : listed;
  }, [activities, value, snapshot]);

  return (
    <SearchSelect
      options={options}
      value={value}
      invalid={invalid}
      placeholder="Select the activity conducted"
      searchLabel="Search activities"
      ariaLabel="Action taken / activity conducted"
      onChange={(id) => {
        const activity = activities.find((item) => item.id === id);
        if (activity) onSelect(activity);
      }}
    />
  );
}
