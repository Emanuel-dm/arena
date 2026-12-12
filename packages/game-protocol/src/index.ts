// WebSocket / Colyseus message contracts between @arena/web and @arena/game-server.
export const GAME_PROTOCOL_VERSION = '1.0.0'

export type RealtimeEvent =
  | 'lobby.join'
  | 'lobby.leave'
  | 'lobby.player_joined'
  | 'lobby.player_left'
  | 'player.move'
  | 'player.presence'
  | 'chat.send'
  | 'chat.message'
  | 'room.create'
  | 'room.join'
  | 'room.leave'
  | 'room.state'

export * from './world'
export * from './chat'
