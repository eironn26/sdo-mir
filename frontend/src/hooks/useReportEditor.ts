import { useCallback, useEffect, useMemo, useReducer, useRef, useState } from 'react';
import { ApiError, api } from '../api/client';
import type { MovFile, ReportDocument } from '../api/types';
import { setNavigationGuard } from '../router';
import { useToast } from '../context/ToastContext';
import { type EditorHeader, type EditorRow, documentToState, headerErrors, mapServerErrors, toPayload } from '../lib/report';

interface EditorState {
  header: EditorHeader;
  rows: EditorRow[];
  revision: number;
}

type Action =
  | { type: 'header'; patch: Partial<EditorHeader> }
  | { type: 'addRow'; row: EditorRow }
  | { type: 'patchRow'; id: string; update: (row: EditorRow) => EditorRow }
  | { type: 'removeRow'; id: string }
  | { type: 'moveRow'; id: string; direction: -1 | 1 }
  | { type: 'files'; id: string; update: (files: MovFile[]) => MovFile[] };

export type SaveState = 'saved' | 'saving' | 'unsaved' | 'error';

const AUTOSAVE_DELAY = 1500;

const reduce = (state: EditorState, action: Action): EditorState => {
  const changed = (next: Partial<EditorState>): EditorState => ({ ...state, ...next, revision: state.revision + 1 });
  switch (action.type) {
    case 'header':
      return changed({ header: { ...state.header, ...action.patch } });
    case 'addRow':
      return changed({ rows: [...state.rows, action.row] });
    case 'patchRow':
      return changed({ rows: state.rows.map((row) => (row.id === action.id ? action.update(row) : row)) });
    case 'removeRow':
      return changed({ rows: state.rows.filter((row) => row.id !== action.id) });
    case 'moveRow': {
      const index = state.rows.findIndex((row) => row.id === action.id);
      const category = state.rows[index].kr_category_id;
      let target = index + action.direction;
      while (state.rows[target] && state.rows[target].kr_category_id !== category) target += action.direction;
      if (!state.rows[target]) return state;
      const rows = [...state.rows];
      [rows[index], rows[target]] = [rows[target], rows[index]];
      return changed({ rows });
    }
    case 'files':
      return { ...state, rows: state.rows.map((row) => (row.id === action.id ? { ...row, mov_files: action.update(row.mov_files) } : row)) };
  }
};

export function useReportEditor(document: ReportDocument, editable: boolean) {
  const toast = useToast();
  const [state, dispatch] = useReducer(reduce, undefined, () => ({ ...documentToState(document), revision: 0 }));
  const [saveState, setSaveState] = useState<SaveState>('saved');
  const [lastSaved, setLastSaved] = useState<Date | null>(new Date(document.report.updated_at));
  const [serverErrors, setServerErrors] = useState<Record<string, string>>({});
  const [saveMessage, setSaveMessage] = useState<string | null>(null);

  const latest = useRef(state);
  latest.current = state;
  const lockVersion = useRef(document.report.lock_version);
  const savedRevision = useRef(0);
  const inFlight = useRef<Promise<boolean> | null>(null);
  const timer = useRef<number>(0);
  const blockedAt = useRef(0);

  const performSave = useCallback(async (): Promise<boolean> => {
    const snapshot = latest.current;
    if (snapshot.revision === savedRevision.current) return true;
    if (Object.keys(headerErrors(snapshot.header)).length > 0) {
      setSaveState('error');
      setSaveMessage('Fix the highlighted fields to save your changes.');
      return false;
    }
    setSaveState('saving');
    try {
      const { data } = await api.put<{ lock_version: number }>(`/reports/${document.report.id}/content`, toPayload(snapshot.header, snapshot.rows, lockVersion.current));
      lockVersion.current = data.lock_version;
      savedRevision.current = snapshot.revision;
      setServerErrors({});
      setSaveMessage(null);
      setLastSaved(new Date());
      setSaveState(latest.current.revision === snapshot.revision ? 'saved' : 'unsaved');
      return true;
    } catch (failure) {
      const error = failure instanceof ApiError ? failure : null;
      setServerErrors(error ? mapServerErrors(error.details, snapshot.rows) : {});
      setSaveMessage(error?.message ?? 'Unable to save. Your changes are kept on this page.');
      setSaveState('error');
      return false;
    }
  }, [document.report.id]);

  const save = useCallback(async (): Promise<boolean> => {
    window.clearTimeout(timer.current);
    if (inFlight.current) await inFlight.current;
    inFlight.current = performSave();
    const result = await inFlight.current;
    inFlight.current = null;
    return result;
  }, [performSave]);

  useEffect(() => {
    if (!editable || state.revision === 0) return;
    setSaveState('unsaved');
    window.clearTimeout(timer.current);
    timer.current = window.setTimeout(() => void save(), AUTOSAVE_DELAY);
    return () => window.clearTimeout(timer.current);
  }, [state.revision, editable, save]);

  useEffect(() => {
    if (!editable) return;
    const warn = (event: BeforeUnloadEvent) => {
      if (latest.current.revision !== savedRevision.current) event.preventDefault();
    };
    window.addEventListener('beforeunload', warn);
    setNavigationGuard(async () => {
      if (latest.current.revision === savedRevision.current) return true;
      if (await save()) return true;
      if (Date.now() - blockedAt.current < 10000) return true;
      blockedAt.current = Date.now();
      toast.error('Your latest changes could not be saved. Try leaving again to discard them.');
      return false;
    });
    return () => {
      window.removeEventListener('beforeunload', warn);
      setNavigationGuard(null);
      if (latest.current.revision !== savedRevision.current) void performSave();
    };
  }, [editable, save, performSave, toast]);

  const actions = useMemo(
    () => ({
      patchHeader: (patch: Partial<EditorHeader>) => dispatch({ type: 'header', patch }),
      addRow: (row: EditorRow) => dispatch({ type: 'addRow', row }),
      patchRow: (id: string, update: (row: EditorRow) => EditorRow) => dispatch({ type: 'patchRow', id, update }),
      removeRow: (id: string) => dispatch({ type: 'removeRow', id }),
      moveRow: (id: string, direction: -1 | 1) => dispatch({ type: 'moveRow', id, direction }),
      updateFiles: (id: string, update: (files: MovFile[]) => MovFile[]) => dispatch({ type: 'files', id, update }),
    }),
    [],
  );

  return { state, actions, save, saveState, saveMessage, lastSaved, serverErrors, headerErrors: headerErrors(state.header) };
}
