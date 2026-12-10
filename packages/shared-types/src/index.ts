export type Uuid = string

export interface Player {
  id: Uuid
  username: string
}

export type ChessMode = 'blitz-3-0' | 'blitz-5-0'
